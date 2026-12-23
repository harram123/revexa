<?php
namespace App\Services;

use Illuminate\Support\Facades\Storage;

class ImageOptimizer
{
    public static function thumbnailPath(string $path): ?string
    {
        return preg_match('~^chat/([a-f0-9-]{36})\.(?:jpg|jpeg|png|webp|gif)$~D',$path,$m)?'chat-thumbnails/'.$m[1].'.jpg':null;
    }

    public static function thumbnail(string $path): ?string
    {
        $target=self::thumbnailPath($path);$disk=Storage::disk('local');
        if (!$target || !config('crm.image_optimization') || !extension_loaded('gd')) return null;
        if ($disk->exists($target)) return $target;
        try {
            $data=$disk->get($path);if (!$data || strlen($data)>2097152)return null;
            $bytes=self::resize($data,640,'image/jpeg');
            return $bytes && $disk->put($target,$bytes,['visibility'=>'private'])?$target:null;
        } catch (\Throwable $e) {return null;}
    }

    // Return null to preserve the validated original when GD or memory is unavailable.
    public static function resize(string $data,int $limit,string $mime): ?string
    {
        if (!config('crm.image_optimization')||!extension_loaded('gd'))return null;
        $info=@getimagesizefromstring($data);
        if (!$info || $info[0]*$info[1]>10000000 || min($info[0],$info[1])<1) return null;
        $memory=ini_get('memory_limit');$cap=(int)$memory;
        if (str_ends_with(strtolower($memory),'g'))$cap*=1073741824;elseif(str_ends_with(strtolower($memory),'m'))$cap*=1048576;elseif(str_ends_with(strtolower($memory),'k'))$cap*=1024;
        if ($cap>0 && $cap-memory_get_usage(true)<$info[0]*$info[1]*8+16000000)return null;
        $source=@imagecreatefromstring($data);if (!$source)return null;
        $ratio=min(1,$limit/max($info[0],$info[1]));$w=max(1,(int)round($info[0]*$ratio));$h=max(1,(int)round($info[1]*$ratio));
        $dest=imagecreatetruecolor($w,$h);if (!$dest){imagedestroy($source);return null;}
        try {
            if ($mime==='image/jpeg') imagefill($dest,0,0,imagecolorallocate($dest,255,255,255));
            else {imagealphablending($dest,false);imagesavealpha($dest,true);imagefill($dest,0,0,imagecolorallocatealpha($dest,0,0,0,127));}
            imagecopyresampled($dest,$source,0,0,0,0,$w,$h,$info[0],$info[1]);
            ob_start();try {$ok=match($mime){'image/jpeg'=>imagejpeg($dest,null,82),'image/png'=>imagepng($dest,null,6),'image/webp'=>function_exists('imagewebp')&&imagewebp($dest,null,82),default=>false};$out=ob_get_contents();}finally{ob_end_clean();}
            return $ok&&is_string($out)&&strlen($out)>0&&strlen($out)<=2097152?$out:null;
        } finally {imagedestroy($source);imagedestroy($dest);}
    }
}
