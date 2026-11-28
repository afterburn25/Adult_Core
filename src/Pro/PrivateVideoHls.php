<?php

declare(strict_types=1);

namespace AdultCore\Pro;

use RuntimeException;

/**
 * Private two-rendition HLS VOD preparation for trusted short normalized MP4s.
 * No media authorization, HTTP routes, player, publication or live streaming.
 */
final class PrivateVideoHls
{
    private const MAX_INPUT=67108864;
    private const MAX_BUNDLE=100663296;
    private const MAX_SEGMENTS=64;

    public function __construct(private readonly string $root) {}

    public function render(string $inputKey,string $bundleKey):array
    {
        if(PHP_SAPI!=='cli'||preg_match('/^[a-f0-9]{40}$/D',$inputKey)!==1
            ||preg_match('/^[a-f0-9]{40}$/D',$bundleKey)!==1)
            throw new RuntimeException('Invalid private HLS request.');
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try{return $this->prepare($inputKey,$bundleKey);}
        finally{fclose($guard);}
    }

    private function prepare(string $inputKey,string $bundleKey):array
    {
        $root=realpath($this->root);
        if($root===false)throw new RuntimeException('Private video root unavailable.');
        $dir=$root.'/storage/pro-video-work';
        foreach([$root.'/storage',$dir] as $d)$this->privateStat($d,true);
        $input=$dir.'/'.$inputKey.'.mp4';
        $before=$this->privateStat($input);
        if($before['size']<1||$before['size']>self::MAX_INPUT
            ||(new \finfo(FILEINFO_MIME_TYPE))->file($input)!=='video/mp4')
            throw new RuntimeException('Invalid normalized private MP4.');
        $dest=$dir.'/'.$bundleKey.'.hls';
        // Serialize cooperating bundle publication. The persistent mutex is
        // outside the workspace and excluded from recoverable site files.
        $lockPath=$root.'/storage/.pro-hls-publish.lock';
        if(is_link($lockPath)||(file_exists($lockPath)&&!is_file($lockPath)))
            throw new RuntimeException('Unsafe HLS publication mutex.');
        $mask=umask(0077);
        try{$lock=@fopen($lockPath,'c+b');}finally{umask($mask);}
        if(!is_resource($lock))throw new RuntimeException('Cannot open HLS publication mutex.');
        $stage=null;$stageStat=null;$created=false;
        try{
            $opened=fstat($lock);
            if(!is_array($opened)||$opened['size']!==0||!$this->same($lockPath,$opened)
                ||!flock($lock,LOCK_EX|LOCK_NB)||!$this->same($lockPath,$opened))
                throw new RuntimeException('HLS publication mutex is unsafe or busy.');
            if(file_exists($dest)||is_link($dest))throw new RuntimeException('Private HLS bundle already exists.');
            $source=$this->probe($input);
            $w=$source['width'];$h=$source['height'];
            $factor=min(1,640/$w,360/$h);
            $lowW=(int)floor($w*$factor/2)*2;$lowH=(int)floor($h*$factor/2)*2;
            if($lowW<2||$lowH<2||($lowW===$w&&$lowH===$h))
                throw new RuntimeException('Source too small for distinct adaptive renditions.');
            $stage=$dir.'/.hls-'.bin2hex(random_bytes(16));
            if(!mkdir($stage,0700))throw new RuntimeException('Cannot reserve private HLS stage.');
            $created=true;
            $stageStat=$this->privateStat($stage,true);
            $profiles=[
                'low'=>[$lowW,$lowH,'700k','1400k','96k'],
                'high'=>[$w,$h,'2500k','5000k','128k'],
            ];
            $reports=[];
            foreach($profiles as $name=>[$width,$height,$rate,$buffer,$audioRate]){
                $variant=$stage.'/'.$name;
                if(!mkdir($variant,0700))throw new RuntimeException('Cannot create private rendition.');
                $args=['/usr/bin/ffmpeg','-hide_banner','-nostdin','-loglevel','error','-xerror','-y',
                    '-max_alloc','67108864','-protocol_whitelist','file','-f','mov','-enable_drefs','0',
                    '-use_absolute_path','0','-threads','1','-i',$input,'-map','0:v:0','-map','0:a:0?',
                    '-map_metadata','-1','-map_chapters','-1','-sn','-dn','-filter_threads','1',
                    '-vf','fps=30,scale='.$width.':'.$height.',setsar=1',
                    '-c:v','libx264','-preset','fast','-pix_fmt','yuv420p','-threads','2','-crf','23',
                    '-maxrate',$rate,'-bufsize',$buffer,'-g','60','-keyint_min','60','-sc_threshold','0',
                    '-c:a','aac','-ac','2','-ar','48000','-b:a',$audioRate,'-t','121',
                    '-f','hls','-hls_time','2','-hls_playlist_type','vod','-hls_flags','independent_segments',
                    '-start_number','0','-hls_segment_filename',$variant.'/seg-%05d.ts',$variant.'/index.m3u8'];
                $mask=umask(0077);
                try{$this->run($args,180,false,$stage);}
                finally{umask($mask);}
                $report=$this->verifyVariant($variant,$source['duration']);
                $reports[$name]=$report+['width'=>$width,'height'=>$height];
            }
            $low=$reports['low'];$high=$reports['high'];
            if(count($low['durations'])!==count($high['durations']))
                throw new RuntimeException('Adaptive renditions have different segment counts.');
            foreach($low['durations'] as $i=>$seconds)
                if(abs($seconds-$high['durations'][$i])>0.05)
                    throw new RuntimeException('Adaptive segment boundaries differ.');
            $master="#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-INDEPENDENT-SEGMENTS\n";
            foreach($reports as $name=>$report){
                $master.='#EXT-X-STREAM-INF:BANDWIDTH='.$report['bandwidth']
                    .',RESOLUTION='.$report['width'].'x'.$report['height']."\n".$name."/index.m3u8\n";
            }
            $this->writePrivate($stage.'/master.m3u8',$master);
            // The Pro lifetime guard has already validated the installed
            // signed site identity. Bind every validated file to that site.
            $key=require $root.'/config/app-key.php';
            if(!is_string($key))throw new RuntimeException('Private HLS signing key unavailable.');
            PrivateHlsIntegrity::seal($stage,$bundleKey,$key,count($low['durations']));
            $bytes=$this->checkBudget($stage);
            $after=$this->privateStat($input);
            if(!$this->same($input,$before))throw new RuntimeException('Normalized input identity changed.');
            foreach(['size','mtime','ctime'] as $field)
                if($before[$field]!==$after[$field])throw new RuntimeException('Normalized input changed.');
            ProJobAdmission::assertMayAccept($root);
            if(!$this->same($lockPath,$opened)||!$this->same($stage,$stageStat,true)
                ||file_exists($dest)||is_link($dest)||!rename($stage,$dest))
                throw new RuntimeException('Cannot publish private HLS bundle.');
            $created=false;
            return ['bytes'=>$bytes,'duration_seconds'=>$source['duration'],
                'renditions'=>array_map(static fn(array $r):array=>[
                    'width'=>$r['width'],'height'=>$r['height'],'segments'=>count($r['durations']),
                    'bandwidth'=>$r['bandwidth']],$reports)];
        }finally{
            if($created&&is_array($stageStat)&&$this->same($stage,$stageStat,true))$this->removeStage($stage);
            fclose($lock);
        }
    }

    /** Only normalized H.264/AAC or silent MP4 inputs are accepted. */
    private function probe(string $input):array
    {
        $raw=$this->run(['/usr/bin/ffprobe','-v','error','-max_alloc','67108864',
            '-protocol_whitelist','file','-f','mov','-enable_drefs','0','-use_absolute_path','0',
            '-show_entries','format=duration:stream=codec_type,codec_name,width,height,duration,sample_aspect_ratio:stream_disposition=attached_pic',
            '-of','json',$input],15,true);
        $data=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if(!is_array($data['streams']??null)||count($data['streams'])>2)
            throw new RuntimeException('Unsupported normalized stream inventory.');
        $video=null;$audio=null;
        foreach($data['streams'] as $s){
            if(($s['codec_type']??null)==='video'&&$video===null
                &&($s['codec_name']??null)==='h264'&&($s['disposition']['attached_pic']??1)===0)$video=$s;
            elseif(($s['codec_type']??null)==='audio'&&$audio===null&&($s['codec_name']??null)==='aac')$audio=$s;
            else throw new RuntimeException('Unsupported normalized video or audio codec.');
        }
        $w=$video['width']??null;$h=$video['height']??null;
        $duration=$this->duration($data['format']['duration']??null);
        if(!is_int($w)||!is_int($h)||$w<2||$h<2||$w%2!==0||$h%2!==0||$w>1280||$h>720
            ||($video['sample_aspect_ratio']??null)!=='1:1'
            ||abs($duration-$this->duration($video['duration']??null))>0.25
            ||($audio!==null&&abs($duration-$this->duration($audio['duration']??null))>0.25))
            throw new RuntimeException('MP4 is not a supported short normalized video.');
        return ['width'=>$w,'height'=>$h,'duration'=>$duration];
    }

    private function duration(mixed $s):float
    {
        if(!is_string($s)||preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$s)!==1
            ||(float)$s<=0||(float)$s>120.0)throw new RuntimeException('Invalid short video duration.');
        return (float)$s;
    }

    /** Exact local VOD playlist grammar: no URLs, keys or arbitrary tags. */
    private function verifyVariant(string $dir,float $expectedDuration):array
    {
        $this->privateStat($dir,true);
        $path=$dir.'/index.m3u8';$stat=$this->privateStat($path);
        if($stat['size']<1||$stat['size']>16384)throw new RuntimeException('Invalid HLS playlist size.');
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))throw new RuntimeException('Cannot open private playlist.');
        try{
            $opened=fstat($fp);
            if(!is_array($opened)||!$this->same($path,$opened)
                ||(function_exists('fsync')&&!fsync($fp)))
                throw new RuntimeException('Private playlist identity or sync failed.');
            $raw=stream_get_contents($fp,16385);
        }finally{fclose($fp);}
        if(!is_string($raw)||strlen($raw)!==$stat['size'])throw new RuntimeException('Cannot read HLS playlist.');
        $lines=explode("\n",rtrim($raw,"\n"));
        if(array_slice($lines,0,2)!==['#EXTM3U','#EXT-X-VERSION:6']
            ||!preg_match('/^#EXT-X-TARGETDURATION:([1-3])$/D',$lines[2]??'',$m)
            ||array_slice($lines,3,3)!==['#EXT-X-MEDIA-SEQUENCE:0','#EXT-X-PLAYLIST-TYPE:VOD','#EXT-X-INDEPENDENT-SEGMENTS']
            ||array_pop($lines)!=='#EXT-X-ENDLIST')
            throw new RuntimeException('Unexpected local HLS playlist header or footer.');
        $durations=[];$bandwidth=0;$expected=['index.m3u8'=>true];
        for($i=6;$i<count($lines);$i+=2){
            $index=count($durations);$name=sprintf('seg-%05d.ts',$index);
            if($index>=self::MAX_SEGMENTS||!preg_match('/^#EXTINF:([0-9]+(?:\.[0-9]+)?),$/D',$lines[$i],$d)
                ||($lines[$i+1]??null)!==$name)
                throw new RuntimeException('Unsafe or nonsequential HLS segment reference.');
            $seconds=(float)$d[1];
            if($seconds<=0||$seconds>2.1||round($seconds)>(int)$m[1])
                throw new RuntimeException('Unexpected HLS segment duration.');
            $segment=$dir.'/'.$name;$s=$this->privateStat($segment);
            if($s['size']<188||$s['size']>8388608||$s['size']%188!==0)
                throw new RuntimeException('Invalid MPEG transport stream size.');
            $fp=@fopen($segment,'rb');
            if(!is_resource($fp))throw new RuntimeException('Cannot open private segment.');
            try{
                $opened=fstat($fp);
                if(!is_array($opened)||!$this->same($segment,$opened)||fread($fp,1)!=="\x47"
                    ||(function_exists('fsync')&&!fsync($fp)))
                    throw new RuntimeException('Invalid private MPEG transport stream.');
            }finally{fclose($fp);}
            $expected[$name]=true;$durations[]=$seconds;
            $bandwidth=max($bandwidth,(int)ceil($s['size']*8/$seconds*1.05));
        }
        if($durations===[]||abs(array_sum($durations)-$expectedDuration)>0.25)
            throw new RuntimeException('HLS rendition duration differs from source.');
        foreach(new \FilesystemIterator($dir,\FilesystemIterator::SKIP_DOTS) as $entry){
            if(!isset($expected[$entry->getFilename()]))throw new RuntimeException('Unexpected HLS rendition file.');
            unset($expected[$entry->getFilename()]);
        }
        if($expected!==[])throw new RuntimeException('HLS rendition inventory incomplete.');
        return ['durations'=>$durations,'bandwidth'=>$bandwidth];
    }

    private function checkBudget(string $stage,bool $writing=false):int
    {
        $bytes=0;$seen=0;
        $walk=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS));
        foreach($walk as $entry){
            if(++$seen>2*(self::MAX_SEGMENTS+2)+1)throw new RuntimeException('HLS file count exceeds budget.');
            $path=$entry->getPathname();
            clearstatcache(true,$path);
            // FFmpeg may rename a transient playlist during a live scan.
            // Final validation still rejects missing or unexpected files.
            $s=@lstat($path);
            if($writing&&$s===false)continue;
            if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0)
                throw new RuntimeException('Unsafe HLS stage file.');
            $bytes+=$s['size'];
            if($bytes>self::MAX_BUNDLE)throw new RuntimeException('HLS bundle exceeds output budget.');
        }
        return $bytes;
    }

    private function writePrivate(string $path,string $data):void
    {
        $mask=umask(0077);
        try{$fp=@fopen($path,'x+b');}finally{umask($mask);}
        if(!is_resource($fp))throw new RuntimeException('Cannot write private master playlist.');
        try{
            $s=fstat($fp);
            if(!is_array($s)||!$this->same($path,$s)||fwrite($fp,$data)!==strlen($data)
                ||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                throw new RuntimeException('Private master playlist write failed.');
        }finally{fclose($fp);}
    }

    private function privateStat(string $path,bool $directory=false):array
    {
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==($directory?0040000:0100000)||($s['mode']&0077)!==0)
            throw new RuntimeException('Unsafe private HLS path.');
        return $s;
    }

    private function same(string $path,array $before,bool $directory=false):bool
    {
        clearstatcache(true,$path);$s=@lstat($path);
        return is_array($s)&&($s['mode']&0170000)===($directory?0040000:0100000)
            &&($s['mode']&0077)===0&&$s['dev']===$before['dev']&&$s['ino']===$before['ino'];
    }

    private function removeStage(string $stage):void
    {
        // Only the privately reserved stage is ours. Never follow symlinks.
        $walk=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach($walk as $e){
            if($e->isDir()&&!$e->isLink())@rmdir($e->getPathname());
            else @unlink($e->getPathname());
        }
        @rmdir($stage);
    }

    /** Fixed local executable vectors; bounded stdout and stage growth. */
    private function run(array $args,int $seconds,bool $capture=false,?string $stage=null):string
    {
        $binary=$args[0];$mode=@fileperms($binary);
        if(!is_file($binary)||!is_executable($binary)||!is_int($mode)||($mode&0022)!==0||!function_exists('proc_open'))
            throw new RuntimeException('Trusted system video tools unavailable.');
        $proc=@proc_open($args,[0=>['file','/dev/null','r'],1=>$capture?['pipe','w']:['file','/dev/null','w'],
            2=>['file','/dev/null','w']],$pipes,null,['PATH'=>'/usr/bin:/bin','LANG'=>'C']);
        if(!is_resource($proc))throw new RuntimeException('Cannot start local video tool.');
        $deadline=hrtime(true)+$seconds*1000000000;$status=null;$raw='';
        try{
            if($capture&&!stream_set_blocking($pipes[1],false))throw new RuntimeException('Cannot configure probe.');
            do{
                if($capture){
                    $chunk=fread($pipes[1],8192);
                    if(!is_string($chunk)||strlen($raw.$chunk)>65536)throw new RuntimeException('Probe output exceeded limit.');
                    $raw.=$chunk;
                }
                if($stage!==null)$this->checkBudget($stage,true);
                $status=proc_get_status($proc);
                if(!$status['running'])break;
                if(hrtime(true)>=$deadline)throw new RuntimeException('Private HLS processing exceeded deadline.');
                usleep(50000);
            }while(true);
            if($status['exitcode']!==0)throw new RuntimeException('Local video tool failed.');
            if($capture){
                $tail=stream_get_contents($pipes[1],65537-strlen($raw));
                if(!is_string($tail)||strlen($raw.$tail)>65536)throw new RuntimeException('Probe output exceeded limit.');
                $raw.=$tail;
            }
            return $raw;
        }finally{
            if($status===null||$status['running'])proc_terminate($proc,9);
            if($capture&&isset($pipes[1])&&is_resource($pipes[1]))fclose($pipes[1]);
            proc_close($proc);
        }
    }
}
