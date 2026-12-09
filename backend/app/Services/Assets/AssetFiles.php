<?php

namespace App\Services\Assets;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Asset files — private disk पर, असली content (finfo) से mime जाँच।
 * SVG / HTML कभी नहीं (script चल सकता है); serve करते समय nosniff + sandbox CSP।
 */
class AssetFiles
{
    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    /** @return array{file_path: string, mime_type: string, file_size: int, width: int|null, height: int|null} */
    public function storeUpload(UploadedFile $file, string $folder): array
    {
        return $this->storeBytes((string) file_get_contents((string) $file->getRealPath()), $folder);
    }

    /** @return array{file_path: string, mime_type: string, file_size: int, width: int|null, height: int|null} */
    public function storeBytes(string $bytes, string $folder): array
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::EXT[$mime]) || ! in_array($mime, config('assets.upload.mimes'), true)) {
            throw ValidationException::withMessages(['file' => 'Only JPG, PNG, WebP or GIF images are allowed.']);
        }
        if (strlen($bytes) > config('assets.upload.max_kb') * 1024) {
            throw ValidationException::withMessages(['file' => 'The image is larger than '.(config('assets.upload.max_kb') / 1024).' MB.']);
        }
        $size = @getimagesizefromstring($bytes) ?: [null, null];
        $path = trim($folder, '/').'/'.Str::ulid()->toBase32().'.'.self::EXT[$mime];
        Storage::disk(config('assets.disk'))->put($path, $bytes);

        return [
            'file_path' => $path,
            'mime_type' => $mime,
            'file_size' => strlen($bytes),
            'width' => $size[0] ? (int) $size[0] : null,
            'height' => $size[1] ? (int) $size[1] : null,
        ];
    }

    public function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(config('assets.disk'))->delete($path);
        }
    }

    public static function tenantFolder(int $tenantId): string
    {
        return "tenants/{$tenantId}/assets";
    }
}
