<?php
namespace App\Services;

/** Rebuild a raster image from decoded pixels. This is NOT malware scanning. */
final class ChatRasterNormalizer
{
    private const MAX_BYTES = 2097152;
    private const MAX_PIXELS = 10000000;
    private const MAX_SIDE = 2000;
    private const TYPES = ['image/jpeg'=>IMAGETYPE_JPEG, 'image/png'=>IMAGETYPE_PNG, 'image/webp'=>IMAGETYPE_WEBP];

    public static function supports(string $mime): bool
    {
        return isset(self::TYPES[$mime]);
    }

    public static function available(string $mime = 'image/jpeg'): bool
    {
        if (!self::supports($mime) || !extension_loaded('gd') || !function_exists('imagecreatefromstring')) return false;
        $encoder = match($mime) {'image/jpeg'=>'imagejpeg','image/png'=>'imagepng','image/webp'=>'imagewebp'};
        $decoder = match($mime) {'image/jpeg'=>'imagecreatefromjpeg','image/png'=>'imagecreatefrompng','image/webp'=>'imagecreatefromwebp'};
        return function_exists($encoder) && function_exists($decoder);
    }

    public static function normalize(string $path, string $mime): ?string
    {
        if (!self::available($mime) || !is_file($path) || !is_readable($path)) return null;
        $size = @filesize($path);
        if (!$size || $size > self::MAX_BYTES) return null;
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES+1);
        if (!is_string($bytes) || strlen($bytes) !== $size) return null;
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info[2]??null) !== self::TYPES[$mime]) return null;
        [$width,$height] = $info;
        if ($width<1 || $height<1 || $width>6000 || $height>6000 || $width*$height>self::MAX_PIXELS) return null;
        // Bound allocations, including both source and destination images.
        $ratio = min(1,self::MAX_SIDE/max($width,$height));
        $w = max(1,(int)round($width*$ratio)); $h = max(1,(int)round($height*$ratio));
        $limit = ini_get('memory_limit');
        $cap = function_exists('ini_parse_quantity') ? ini_parse_quantity((string)$limit) : (int)$limit*1048576;
        if ($cap>0 && $cap-memory_get_usage(true)<($width*$height+$w*$h)*8+16777216) return null;
        $src = $dst = null;
        try {
            // No original metadata, trailing bytes, or original compressed stream are preserved.
            $src = @imagecreatefromstring($bytes);
            if (!$src || imagesx($src)!==$width || imagesy($src)!==$height) return null;
            $dst = @imagecreatetruecolor($w,$h);
            if (!$dst) return null;
            if ($mime==='image/jpeg') {
                imagefill($dst,0,0,imagecolorallocate($dst,255,255,255));
            } else {
                imagealphablending($dst,false); imagesavealpha($dst,true);
                imagefill($dst,0,0,imagecolorallocatealpha($dst,0,0,0,127));
            }
            if (!imagecopyresampled($dst,$src,0,0,0,0,$w,$h,$width,$height)) return null;
            ob_start();
            try {
                $ok = match($mime) {'image/jpeg'=>@imagejpeg($dst,null,85),'image/png'=>@imagepng($dst,null,6),'image/webp'=>@imagewebp($dst,null,85)};
                $out = ob_get_contents();
            } finally { ob_end_clean(); }
            if (!$ok || !is_string($out) || $out==='' || strlen($out)>self::MAX_BYTES) return null;
            $generated = @getimagesizefromstring($out);
            if (!$generated || $generated[0]!==$w || $generated[1]!==$h || ($generated[2]??null)!==self::TYPES[$mime]) return null;
            return $out;
        } catch (\Throwable $e) { return null; }
        finally { if ($src instanceof \GdImage) imagedestroy($src); if ($dst instanceof \GdImage) imagedestroy($dst); }
    }
}
