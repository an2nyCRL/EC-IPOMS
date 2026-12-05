<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\{Input,Problem};

/** Private raster attachments; no file paths, remote URLs, HTML or SVG are accepted. */
final class StockReceiptImages {
    public const MAX_BYTES=2097152;
    public const MAX_PIXELS=24000000;

    public static function validate(mixed $input):?array {
        if($input===null)return null;
        Problem::require(is_array($input),'RECEIPT_IMAGE','Choose a JPEG, PNG or WebP supplier receipt photo.');
        Input::exactKeys($input,['name','data_url']);
        $url=$input['data_url']??null;
        $maximum=4*intdiv(self::MAX_BYTES+2,3)+64;
        Problem::require(is_string($url)&&strlen($url)<=$maximum,'RECEIPT_IMAGE_SIZE','The supplier receipt photo must be no larger than 2 MiB.');
        Problem::require(preg_match('/\Adata:(image\/(?:jpeg|png|webp));base64,([A-Za-z0-9+\/=]+)\z/D',$url,$m)===1,'RECEIPT_IMAGE','Choose a JPEG, PNG or WebP photo; other file types are not accepted.');
        $bytes=base64_decode($m[2],true);
        Problem::require($bytes!==false&&strlen($bytes)>20&&strlen($bytes)<=self::MAX_BYTES,'RECEIPT_IMAGE_SIZE','The supplier receipt photo is empty, invalid or larger than 2 MiB.');
        $info=@getimagesizefromstring($bytes);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        Problem::require(is_array($info)&&($info['mime']??'')===$m[1]&&$mime===$m[1],'RECEIPT_IMAGE','The photo contents do not match the selected image type.');
        $width=(int)$info[0];$height=(int)$info[1];
        Problem::require($width>0&&$height>0&&$width<=8192&&$height<=8192&&$width*$height<=self::MAX_PIXELS,'RECEIPT_IMAGE_DIMENSIONS','Use a receipt photo up to 8192 pixels per side and 24 megapixels.');
        $container=match($mime){
            'image/jpeg'=>str_starts_with($bytes,"\xff\xd8")&&str_ends_with($bytes,"\xff\xd9"),
            'image/png'=>str_starts_with($bytes,"\x89PNG\r\n\x1a\n")&&str_ends_with($bytes,"\x00\x00\x00\x00IEND\xaeB`\x82"),
            'image/webp'=>str_starts_with($bytes,'RIFF')&&substr($bytes,8,4)==='WEBP'&&(unpack('V',substr($bytes,4,4))[1]+8)===strlen($bytes),
            default=>false
        };
        Problem::require($container,'RECEIPT_IMAGE','The photo is incomplete or has an unsupported image container.');
        $name=Input::text($input['name']??'Supplier receipt',120);
        $name=basename(str_replace('\\','/',$name));
        $name=preg_replace('/[^\p{L}\p{N} ._()\-]/u','_',$name)??'Supplier receipt';
        $name=trim($name," .\t\r\n");
        if($name==='')$name='Supplier receipt';
        return ['original_name'=>$name,'mime_type'=>$mime,'byte_size'=>strlen($bytes),'pixel_width'=>$width,'pixel_height'=>$height,'sha256'=>hash('sha256',$bytes),'content_base64'=>base64_encode($bytes)];
    }

    public static function extension(string $mime):string {
        return match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp',default=>throw new Problem('RECEIPT_IMAGE','The stored image type is unsupported.',500)};
    }
}
