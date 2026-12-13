<?php

namespace App\Services;

use App\Models\ListingEditorDraft;
use App\Models\PropertyImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** The database still stores the original path. Only freshly encoded, metadata-free variants are served. */
class ListingImageService
{
    public function __construct(private readonly CloudAssetStorageService $storage) {}

    public static function isPrivate(string $path): bool
    {
        return str_starts_with($path, 'editor-drafts/') || str_starts_with($path, 'listing-originals/');
    }

    public function store(UploadedFile $file, string $directory, ?string $key = null, bool $cardFirst = false): string
    {
        $bytes = file_get_contents($file->getRealPath());
        if (! is_string($bytes)) throw new RuntimeException('Image unavailable.');
        $prepared=$this->prepareUpload($bytes,$directory,$key,$cardFirst ? ['card'] : null);
        try {
            $this->writeUpload($prepared);
        } catch (\Throwable $error) {
            $this->removeIfUnused($prepared['path']);
            throw $error;
        }
        return $prepared['path'];
    }

    public function prepareUpload(string $bytes, string $directory, ?string $key = null, ?array $only = null, ?string $mime = null): array
    {
        $info=$this->inspect($bytes);
        if ($mime !== null && $mime !== $info['mime']) {
            throw ValidationException::withMessages(['image'=>['نوع الصورة لا يطابق الملف المختار.']]);
        }
        $fingerprint=hash('sha256',$bytes);
        return app(ListingImageEncodingGate::class)->run(function () use ($bytes,$directory,$key,$only,$info,$fingerprint) {
            $image=$this->oriented($bytes,$info);
            try {
                $variants=$this->variants($image,$only,true);
                [$image,$large]=$this->scaleOriginal($image);
                $formats=[IMAGETYPE_JPEG=>['jpg','image/jpeg'],IMAGETYPE_PNG=>['png','image/png'],IMAGETYPE_WEBP=>['webp','image/webp']];
                $format=$info[2];
                // Tiny originals yield little savings and may already be well compressed.
                if ($large || ($format === IMAGETYPE_JPEG && strlen($bytes)>=32768)) {
                    $candidate=$this->encodeBytes($image,$format,88);
                    // The 3072px bound still applies to an already compressed large JPEG.
                    // Try WebP at quality 88 before selecting a larger JPEG.
                    if ($large && $format === IMAGETYPE_JPEG && strlen($candidate)>=strlen($bytes)) {
                        $webp=$this->encodeBytes($image,IMAGETYPE_WEBP,88);
                        if (strlen($webp)<strlen($candidate)) {
                            $candidate=$webp;
                            $format=IMAGETYPE_WEBP;
                        }
                    }
                    if ($large || strlen($candidate)<strlen($bytes)) $bytes=$candidate;
                }
                if (strlen($bytes)>config('listing_media.max_bytes') && $format === IMAGETYPE_PNG) {
                    $bytes=$this->encodeBytes($image,IMAGETYPE_WEBP,88);
                    $format=IMAGETYPE_WEBP;
                }
                if (strlen($bytes)>config('listing_media.max_bytes')) {
                    throw ValidationException::withMessages(['image'=>['تعذر تجهيز هذه الصورة ضمن حد الحجم. اختر صورة أصغر.']]);
                }
                [$extension,$canonicalMime]=$formats[$format];
                $path=trim($directory,'/').'/'.($key ?? (string) Str::uuid()).'-'.$fingerprint.'.'.$extension;
                return ['path'=>$path,'bytes'=>$bytes,'mime'=>$canonicalMime,'variants'=>$variants];
            } finally {
                imagedestroy($image);
            }
        });
    }

    public function writeUpload(array $prepared): void
    {
        $this->storage->writePrivate($prepared['path'],$prepared['bytes'],$prepared['mime']);
        foreach ($prepared['variants'] as $variant=>$encoded) {
            $this->storage->writePrivate($this->variantPath($prepared['path'],$variant),$encoded,'image/jpeg');
        }
    }

    private function scaleOriginal(\GdImage $image): array
    {
        $width=imagesx($image); $height=imagesy($image);
        $ratio=3072/max($width,$height);
        if ($ratio >= 1) return [$image,false];
        $w=max(1,(int)round($width*$ratio)); $h=max(1,(int)round($height*$ratio));
        $scaled=imagecreatetruecolor($w,$h);
        imagealphablending($scaled,false);
        imagesavealpha($scaled,true);
        imagecopyresampled($scaled,$image,0,0,0,0,$w,$h,$width,$height);
        imagedestroy($image);
        return [$scaled,true];
    }

    public function prepareVariants(string $path): void
    {
        $missing = [];
        foreach (array_keys(config('listing_media.variants')) as $variant) {
            if (! $this->storage->existsPrivate($this->variantPath($path, $variant))) $missing[] = $variant;
        }
        if ($missing === []) return;
        $bytes = $this->storage->readBytes($path, self::isPrivate($path));
        foreach ($this->encode($bytes, $this->inspect($bytes), $missing) as $variant => $jpeg) {
            $this->storage->writePrivate($this->variantPath($path, $variant), $jpeg, 'image/jpeg');
        }
    }

    public function matches(UploadedFile $file, string $path): bool
    {
        if (preg_match('/-([a-f0-9]{64})\.(?:jpg|png|webp)$/D', $path, $match)) return hash_equals($match[1], hash_file('sha256', $file->getRealPath()));
        // Old image keys predate content fingerprints. Preserve their existing retry behavior.
        return true;
    }

    /** Public professional photos are separate from verification evidence. */
    public function sanitizedProfessionalPhoto(string $bytes): string
    {
        return $this->encode($bytes, $this->inspect($bytes), ['card'], false)['card'];
    }

    public function variantPath(string $path, string $variant): string
    {
        abort_unless(array_key_exists($variant, config('listing_media.variants')), 422, 'نسخة الصورة غير صالحة.');
        return 'listing-display/'.app(ListingWatermarkService::class)->version().'/'.hash('sha256', $path).'/'.$variant.'.jpg';
    }

    public function response(string $path, string $variant, bool $published = false, ?string $representation = null)
    {
        $target = $this->variantPath($path, $variant);
        $headers = [
            'Content-Type'=>'image/jpeg', 'X-Content-Type-Options'=>'nosniff',
            'Cache-Control'=>$published ? 'public, max-age=0, s-maxage=0, must-revalidate' : 'private, no-store',
            'Vary'=>'Authorization, Cookie',
            'X-Aqer-Image-Variant'=>$variant,
        ];
        if ($published) {
            $headers['ETag'] = '"'.hash('sha256', $target.$representation.json_encode(config('listing_media.variants.'.$variant))).'"';
            if (request()->header('If-None-Match') === $headers['ETag']) {
                return response('', 304, $headers);
            }
        }
        $cached = $this->storage->responsePrivateIfExists($target, null, $headers);
        if ($cached !== null) return $cached;
        // Compatibility for historical internal images: sanitize on demand, never return the raw original.
        $bytes = $this->storage->readBytes($path, self::isPrivate($path));
        $encoded = $this->encode($bytes, $this->inspect($bytes), [$variant])[$variant];
        $this->storage->writePrivate($target, $encoded, 'image/jpeg');
        // The acknowledged upload already came from these exact safe bytes.
        // A second remote download adds worker occupancy without validation.
        return response($encoded, 200, $headers);
    }

    public function removeIfUnused(string $path, bool $throwOnFailure = false): void
    {
        if (PropertyImage::query()->where('path', $path)->exists()) return;
        foreach (ListingEditorDraft::query()->select(['id','images'])->cursor() as $draft) {
            if (in_array($path, array_values($draft->images ?? []), true)) return;
        }
        // Normal editor cleanup is best effort after a confirmed save.
        // Account erasure opts into failure propagation before its transaction commits.
        try {
            // A flag change must not strand derivatives from before activation or rollback.
            $versions = ['v1'];
            $watermarks = explode(',', (string) config('privacy_retention.retired_image_watermark_hashes'));
            $watermarks[] = (string) config('listing_media.watermark.approved_sha256');
            foreach (array_unique(array_map('trim', $watermarks)) as $approved) {
                if (preg_match('/^[a-f0-9]{64}$/D', $approved)) $versions[] = 'v2-wm-'.substr($approved, 0, 20);
            }
            foreach ($versions as $version) foreach (array_keys(config('listing_media.variants')) as $variant) {
                $this->storage->deletePrivate('listing-display/'.$version.'/'.hash('sha256', $path).'/'.$variant.'.jpg');
            }
            if (self::isPrivate($path)) $this->storage->deletePrivate($path); else $this->storage->deletePublic($path);
        } catch (\Throwable $error) {
            if ($throwOnFailure) throw $error;
            report($error);
        }
    }

    private function inspect(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if (strlen($bytes) > config('listing_media.max_bytes') || !is_array($info) ||
            !in_array($info[2], [IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP], true) ||
            $info[0] < 1 || $info[1] < 1 || max($info[0],$info[1]) > config('listing_media.max_side') ||
            $info[0] * $info[1] > config('listing_media.max_pixels')) {
            throw ValidationException::withMessages(['image'=>['استخدم صورة JPG أو PNG أو WebP حتى 8 ميجابايت و24 مليون بكسل.']]);
        }
        return $info;
    }

    private function encode(string $bytes, array $info, ?array $only = null, bool $watermark = true): array
    {
        // 24MP decode/rotation allocates much more than its compressed bytes.
        // Reject contention before decoding instead of exhausting the runtime.
        return app(ListingImageEncodingGate::class)->run(function () use ($bytes,$info,$only,$watermark) {
            $image=$this->oriented($bytes,$info);
            try { return $this->variants($image,$only,$watermark); }
            finally { imagedestroy($image); }
        });
    }

    private function oriented(string $bytes, array $info): \GdImage
    {
        $image=@imagecreatefromstring($bytes);
        if (!$image) throw ValidationException::withMessages(['image'=>['تعذر قراءة الصورة. اختر صورة أخرى.']]);
        $orientation=$info[2] === IMAGETYPE_JPEG ? $this->orientation($bytes) : 1;
        if (in_array($orientation,[2,4,5,7],true)) imageflip($image,$orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        $angle=[3=>180,5=>90,6=>-90,7=>-90,8=>90][$orientation] ?? 0;
        if (!$angle) return $image;
        $rotated=imagerotate($image,$angle,0);
        imagedestroy($image);
        if (!$rotated) throw new RuntimeException('Image rotation failed.');
        return $rotated;
    }

    private function variants(\GdImage $image, ?array $only, bool $watermark): array
    {
        $width=imagesx($image); $height=imagesy($image); $result=[];
        foreach (config('listing_media.variants') as $variant=>[$edge,$quality]) {
            if ($only !== null && !in_array($variant,$only,true)) continue;
            $scale=min(1,$edge/max($width,$height));
            $w=max(1,(int)round($width*$scale)); $h=max(1,(int)round($height*$scale));
            $output=imagecreatetruecolor($w,$h);
            try {
                imagefill($output,0,0,imagecolorallocate($output,255,255,255));
                imagecopyresampled($output,$image,0,0,0,0,$w,$h,$width,$height);
                if ($watermark) app(ListingWatermarkService::class)->apply($output);
                $result[$variant]=$this->encodeBytes($output,IMAGETYPE_JPEG,$quality);
            } finally {
                imagedestroy($output);
            }
        }
        return $result;
    }

    private function encodeBytes(\GdImage $image, int $format, int $quality): string
    {
        ob_start();
        try {
            $written=match ($format) {
                IMAGETYPE_JPEG=>imagejpeg($image,null,$quality),
                IMAGETYPE_WEBP=>imagewebp($image,null,$quality),
                IMAGETYPE_PNG=>imagepng($image,null,6),
            };
            if (!$written) throw new RuntimeException('Image encoding failed.');
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function orientation(string $bytes): int
    {
        // PHP's bundled EXIF reader inspects a private temporary stream, never an uploaded URL.
        $file = tmpfile();
        if (!$file) throw new RuntimeException('Image processing unavailable.');
        try {
            fwrite($file,$bytes); $path=stream_get_meta_data($file)['uri'];
            $exif = function_exists('exif_read_data') ? @exif_read_data($path,'IFD0',true,false) : false;
            return (int)($exif['IFD0']['Orientation'] ?? 1);
        } finally { fclose($file); }
    }
}
