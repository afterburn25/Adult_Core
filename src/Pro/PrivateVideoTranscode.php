<?php

declare(strict_types=1);

namespace AdultCore\Pro;

use RuntimeException;

/**
 * Trusted local, short-video MP4 conversion primitive. No upload, asset
 * authorization, registration, HTTP playback or publication is implied.
 */
final class PrivateVideoTranscode
{
    private const MAX_INPUT=268435456;
    private const MAX_OUTPUT=67108864;
    private const MAX_DURATION=120.0;

    public function __construct(private readonly string $root) {}

    /** Convert one already-authorized opaque private MP4 into a new H.264 MP4. */
    public function render(string $inputKey,string $outputKey):array
    {
        if(PHP_SAPI!=='cli'||preg_match('/^[a-f0-9]{40}$/D',$inputKey)!==1
            ||preg_match('/^[a-f0-9]{40}$/D',$outputKey)!==1||$inputKey===$outputKey)
            throw new RuntimeException('Invalid private transcode request.');
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try{return $this->convert($inputKey,$outputKey);}
        finally{fclose($guard);}
    }

    private function convert(string $inputKey,string $outputKey):array
    {
        $root=realpath($this->root);
        if($root===false)throw new RuntimeException('Private video root unavailable.');
        $dir=$root.'/storage/pro-video-work';
        foreach([$root.'/storage',$dir] as $d){
            clearstatcache(true,$d);
            $mode=@fileperms($d);
            if(is_link($d)||!is_dir($d)||!is_int($mode)||($mode&0077)!==0)
                throw new RuntimeException('Private video workspace must be owner-only.');
        }
        $input=$dir.'/'.$inputKey.'.mp4';
        $output=$dir.'/'.$outputKey.'.mp4';
        $before=$this->stat($input);
        if($before['size']<1||$before['size']>self::MAX_INPUT
            ||(new \finfo(FILEINFO_MIME_TYPE))->file($input)!=='video/mp4')
            throw new RuntimeException('Private MP4 input exceeds limits or has invalid type.');
        if(file_exists($output)||is_link($output))throw new RuntimeException('Transcode destination already exists.');
        $source=$this->probe($input);
        if($source['duration']>self::MAX_DURATION||$source['width']>4096||$source['height']>4096
            ||$source['width']*$source['height']>8294400)
            throw new RuntimeException('Input video duration or dimensions exceed tested limits.');
        $temp=$dir.'/.transcode-'.bin2hex(random_bytes(16)).'.mp4';
        $mask=umask(0077);
        try{$fp=@fopen($temp,'x+b');}finally{umask($mask);}
        if(!is_resource($fp))throw new RuntimeException('Cannot reserve private transcode output.');
        $opened=fstat($fp);
        try{
            if(!is_array($opened)||!$this->same($temp,$opened))
                throw new RuntimeException('Unsafe private transcode staging file.');
            $args=['/usr/bin/ffmpeg','-hide_banner','-nostdin','-loglevel','error','-xerror','-y',
                '-max_alloc','67108864','-protocol_whitelist','file','-f','mov',
                '-enable_drefs','0','-use_absolute_path','0','-threads','1','-i',$input,
                '-map','0:v:0','-map','0:a:0?','-map_metadata','-1','-map_chapters','-1','-sn','-dn',
                '-filter_threads','1','-vf','fps=30,scale=1280:720:force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1',
                '-c:v','libx264','-preset','fast','-pix_fmt','yuv420p','-threads','2',
                '-crf','23','-maxrate','3M','-bufsize','6M',
                '-c:a','aac','-ac','2','-ar','48000','-b:a','128k',
                '-t','121','-fs',(string)self::MAX_OUTPUT,'-movflags','+faststart','-f','mp4',$temp];
            $this->run($args,180);
            $result=$this->stat($temp);
            if(!$this->same($temp,$opened)||!$this->same($input,$before)
                ||$result['size']<1||$result['size']>=self::MAX_OUTPUT
                ||(new \finfo(FILEINFO_MIME_TYPE))->file($temp)!=='video/mp4')
                throw new RuntimeException('Private transcode output failed validation.');
            $after=$this->stat($input);
            foreach(['size','mtime','ctime'] as $field)
                if($before[$field]!==$after[$field])throw new RuntimeException('Source video changed during conversion.');
            $converted=$this->probe($temp);
            // A resource-limit stop must not be mistaken for a complete video.
            if($converted['codec']!=='h264'||$converted['width']>1280||$converted['height']>720
                ||$converted['audio']!==$source['audio']||($converted['audio']&&$converted['audio_codec']!=='aac')
                ||abs($converted['duration']-$source['duration'])>0.5
                ||abs($converted['video_duration']-$source['video_duration'])>0.5
                ||($source['audio']&&abs($converted['audio_duration']-$source['audio_duration'])>0.5)
                ||!fflush($fp)||(function_exists('fsync')&&!fsync($fp)))
                throw new RuntimeException('Converted video failed codec, stream or duration verification.');
            ProJobAdmission::assertMayAccept($root);
            if(!$this->same($temp,$opened)||!@link($temp,$output))
                throw new RuntimeException('Cannot publish private MP4 without overwrite.');
            return ['bytes'=>$result['size'],'width'=>$converted['width'],'height'=>$converted['height'],
                'duration_seconds'=>$converted['duration'],'has_audio'=>$converted['audio']];
        }finally{
            if(is_array($opened)&&$this->same($temp,$opened))@unlink($temp);
            fclose($fp);
        }
    }

    private function probe(string $path):array
    {
        $raw=$this->run(['/usr/bin/ffprobe','-v','error','-max_alloc','67108864',
            '-protocol_whitelist','file','-f','mov','-enable_drefs','0','-use_absolute_path','0',
            '-show_entries','format=duration:stream=codec_type,codec_name,width,height,duration:stream_disposition=attached_pic',
            '-of','json',$path],15,true);
        $data=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if(!is_array($data['streams']??null)||count($data['streams'])>2)
            throw new RuntimeException('Unsupported private MP4 stream inventory.');
        $video=null;$audio=null;
        foreach($data['streams'] as $s){
            if(!is_array($s))throw new RuntimeException('Invalid MP4 stream.');
            if(($s['codec_type']??null)==='video'&&$video===null&&($s['disposition']['attached_pic']??1)===0)
                $video=$s;
            elseif(($s['codec_type']??null)==='audio'&&$audio===null)$audio=$s;
            else throw new RuntimeException('Only one video and optional one audio stream are supported.');
        }
        if(!is_array($video)||!is_int($video['width']??null)||!is_int($video['height']??null)
            ||$video['width']<2||$video['height']<2||!is_string($video['codec_name']??null))
            throw new RuntimeException('Invalid MP4 video stream.');
        return ['duration'=>$this->duration($data['format']['duration']??null),
            'video_duration'=>$this->duration($video['duration']??null),
            'width'=>$video['width'],'height'=>$video['height'],'codec'=>$video['codec_name'],
            'audio'=>$audio!==null,'audio_codec'=>$audio['codec_name']??null,
            'audio_duration'=>$audio===null?0.0:$this->duration($audio['duration']??null)];
    }

    private function duration(mixed $value):float
    {
        if(!is_string($value)||preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$value)!==1
            ||!is_finite((float)$value)||(float)$value<=0||(float)$value>121.0)
            throw new RuntimeException('Unsupported private MP4 duration.');
        return (float)$value;
    }

    private function stat(string $path):array
    {
        clearstatcache(true,$path);
        $s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0)
            throw new RuntimeException('Unsafe private video file.');
        return $s;
    }

    private function same(string $path,array $original):bool
    {
        clearstatcache(true,$path);
        $s=@lstat($path);
        return is_array($s)&&($s['mode']&0170000)===0100000&&($s['mode']&0077)===0
            &&$s['dev']===$original['dev']&&$s['ino']===$original['ino'];
    }

    /** Fixed executable and argument vectors only; bounded probe stdout. */
    private function run(array $args,int $seconds,bool $capture=false):string
    {
        $binary=$args[0];$mode=@fileperms($binary);
        if(!is_file($binary)||!is_executable($binary)||!is_int($mode)||($mode&0022)!==0||!function_exists('proc_open'))
            throw new RuntimeException('Trusted system FFmpeg tools unavailable.');
        $proc=@proc_open($args,[0=>['file','/dev/null','r'],
            1=>$capture?['pipe','w']:['file','/dev/null','w'],2=>['file','/dev/null','w']],
            $pipes,null,['PATH'=>'/usr/bin:/bin','LANG'=>'C']);
        if(!is_resource($proc))throw new RuntimeException('Cannot start local video tool.');
        $deadline=hrtime(true)+$seconds*1000000000;
        $status=null;$raw='';
        try{
            if($capture&&!stream_set_blocking($pipes[1],false))
                throw new RuntimeException('Cannot configure bounded video probe.');
            do{
                if($capture){
                    $chunk=fread($pipes[1],8192);
                    if(!is_string($chunk))throw new RuntimeException('Video probe read failed.');
                    $raw.=$chunk;
                    if(strlen($raw)>65536)throw new RuntimeException('Video probe output exceeds limit.');
                }
                $status=proc_get_status($proc);
                if(!$status['running'])break;
                if(hrtime(true)>=$deadline)throw new RuntimeException('Private video processing deadline exceeded.');
                usleep(20000);
            }while(true);
            if($status['exitcode']!==0)throw new RuntimeException('Local video tool refused input.');
            if($capture){
                $tail=stream_get_contents($pipes[1],65537-strlen($raw));
                if(!is_string($tail)||strlen($raw.$tail)>65536)
                    throw new RuntimeException('Video probe output exceeds limit.');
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
