<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Media\ImageMetadataPolicy;
use AdultCore\Media\ImageNormalizer;

$checks=0;
$check=static function(bool $truth,string $message)use(&$checks):void{
    if(!$truth)throw new RuntimeException('Private image normalization test: '.$message);
    ++$checks;
};
if(!ImageNormalizer::available()){
    throw new RuntimeException('CI must provide GD JPEG/PNG/WebP decode and encode support.');
}
$check(ImageNormalizer::dimensionsAllowed(4000,3000),'Twelve-megapixel boundary accepted');
$check(!ImageNormalizer::dimensionsAllowed(4001,3000),'Images above twelve megapixels refused');
$check(!ImageNormalizer::dimensionsAllowed(8193,1),'Oversized individual dimension refused');

$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
$webp=base64_decode('UklGRjoAAABXRUJQVlA4IC4AAACQAQCdASoBAAEAAUAmJaACdLoAA5gA/u/9w+tQjDmc3/37S/8Cd/8Cd/0MAAAA',true);
$jpeg=base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDm6KKK8w/Uz//Z',true);
if(!is_string($png)||!is_string($webp)||!is_string($jpeg))throw new RuntimeException('Normalization fixtures invalid.');
$chunk=static function(string $type,string $data):string{
    return pack('N',strlen($data)).$type.$data.hex2bin(hash('crc32b',$type.$data));
};
$secret='GPSComment=private-normalization-secret';
$metadataPng=substr($png,0,33).$chunk('tEXt',$secret).substr($png,33);
$app1="\xff\xe1".pack('n',strlen($secret)+8)."Exif\x00\x00".$secret;
$metadataJpeg=substr($jpeg,0,2).$app1.substr($jpeg,2);
$webpExifData="Exif\x00\x00".$secret;
$exif='EXIF'.pack('V',strlen($webpExifData)).$webpExifData
    .(strlen($webpExifData)%2===1?"\x00":'');
$metadataWebp=substr($webp,0,4).pack('V',strlen($webp)-8+strlen($exif)).substr($webp,8).$exif;

$dir=sys_get_temp_dir().'/adult-image-normalize-'.bin2hex(random_bytes(6));
if(!mkdir($dir,0700))throw new RuntimeException('Cannot create normalization test directory.');
try{
    foreach([
        ['image/png',$metadataPng],
        ['image/jpeg',$metadataJpeg],
        ['image/webp',$metadataWebp],
    ]as$i=>$fixture){
        [$mime,$bytes]=$fixture;
        $source=$dir.'/source-'.$i;
        $output=$dir.'/output-'.$i;
        file_put_contents($source,$bytes);
        try{
            $result=ImageNormalizer::normalize($source,$mime,$output);
        }catch(RuntimeException $error){
            $diagnostic='';
            if($mime==='image/jpeg'){
                $decoded=imagecreatefromjpeg($source);
                $debug=$dir.'/debug-jpeg';
                if($decoded instanceof GdImage&&imagejpeg($decoded,$debug,90)){
                    imagedestroy($decoded);
                    $data=file_get_contents($debug);
                    $segments=[];$offset=2;$length=is_string($data)?strlen($data):0;
                    while(is_string($data)&&$offset+4<=$length&&ord($data[$offset])===0xff){
                        while($offset<$length&&ord($data[$offset])===0xff)++$offset;
                        if($offset>=$length)break;
                        $marker=ord($data[$offset++]);
                        if($marker===0xd9)break;
                        if($offset+2>$length)break;
                        $size=unpack('n',substr($data,$offset,2))[1];
                        if(!is_int($size)||$size<2||$offset+$size>$length)break;
                        $prefix=$marker>=0xe0&&$marker<=0xef
                            ?':'.bin2hex(substr($data,$offset+2,min(16,$size-2))):'';
                        $segments[]=sprintf('%02x:%d%s',$marker,$size,$prefix);
                        $offset+=$size;
                        if($marker===0xda)break;
                    }
                    $diagnostic=' segments='.implode(',',$segments);
                }
            }
            throw new RuntimeException($mime.' normalization fixture failed: '.$error->getMessage().$diagnostic,0,$error);
        }
        $check($result['mime_type']===$mime&&$result['width']===1&&$result['height']===1,
            $mime.' decoded with dimensions retained');
        $normalized=file_get_contents($output);
        $check(is_string($normalized)&&!str_contains($normalized,$secret),
            $mime.' metadata/trailing payload removed from stored bytes');
        if($mime==='image/jpeg'){
            $check(!str_contains($normalized,'CREATOR: gd-jpeg'),
                'JPEG encoder software comment removed rather than allowlisted');
        }
        ImageMetadataPolicy::assertAllowed($output,$mime);
        $check(true,$mime.' normalized output passes strict delivery policy');
        try{
            ImageNormalizer::normalize($source,$mime,$output);
            $refused=false;
        }catch(RuntimeException){$refused=true;}
        $check($refused,$mime.' refuses an occupied destination');
    }
    $bad=$dir.'/bad';
    file_put_contents($bad,"\x89PNG\r\n\x1a\nnot-an-image");
    try{
        ImageNormalizer::normalize($bad,'image/png',$dir.'/bad-output');
        $refused=false;
    }catch(RuntimeException){$refused=true;}
    $check($refused,'Malformed image cannot reach private storage');
    echo "Passed {$checks} private image normalization checks.\n";
}finally{
    foreach(glob($dir.'/*')?:[]as$file)@unlink($file);
    @rmdir($dir);
}
