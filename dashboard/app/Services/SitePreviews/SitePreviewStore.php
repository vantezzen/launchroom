<?php

declare(strict_types=1);

namespace App\Services\SitePreviews;

use App\Models\Deployment;
use App\Models\SitePreview;
use App\Support\Images\IconImage;
use App\Support\Images\PreviewImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Site preview files on the dashboard's private disk (D166, docs/09 R63):
 * never served directly; SitePreviewController streams them after `view`
 * on the deployment. Paths come from the deployment's public id and the
 * content hash, never from user input:
 * `site-previews/dpl_…/<hash>.<ext>` and `…/icon-<hash>.<ext>`.
 */
final class SitePreviewStore
{
    public const string DISK = 'local';

    public const string ROOT = 'site-previews';

    /**
     * @return array{image_path: string, image_type: string, image_version: string, width: int, height: int}
     */
    public function putImage(Deployment $deployment, PreviewImage $image): array
    {
        $version = $image->version();
        $path = $this->directory($deployment)."/{$version}.{$image->extension}";
        $this->disk()->put($path, $image->bytes);

        return ['image_path' => $path, 'image_type' => $image->extension, 'image_version' => $version, 'width' => $image->width, 'height' => $image->height];
    }

    /**
     * @return array{icon_path: string, icon_type: string, icon_version: string}
     */
    public function putIcon(Deployment $deployment, IconImage $icon): array
    {
        $version = $icon->version();
        $path = $this->directory($deployment)."/icon-{$version}.{$icon->extension}";
        $this->disk()->put($path, $icon->bytes);

        return ['icon_path' => $path, 'icon_type' => $icon->extension, 'icon_version' => $version];
    }

    /**
     * The stored file of $kind (`image` or `icon`), null when missing or
     * outside the deployment's directory.
     *
     * @param  'image'|'icon'  $kind
     */
    public function read(SitePreview $preview, Deployment $deployment, string $kind): ?string
    {
        $path = $kind === 'image' ? $preview->image_path : $preview->icon_path;

        if ($path === null || ! str_starts_with($path, $this->directory($deployment).'/') || str_contains($path, '..')) {
            return null;
        }

        return $this->disk()->get($path);
    }

    /** Removes files of the deployment the row no longer points at. */
    public function prune(SitePreview $preview, Deployment $deployment): void
    {
        foreach ($this->disk()->files($this->directory($deployment)) as $file) {
            if ($file !== $preview->image_path && $file !== $preview->icon_path) {
                $this->disk()->delete($file);
            }
        }
    }

    public function deleteFor(string $deploymentPublicId): void
    {
        $this->disk()->deleteDirectory(self::ROOT.'/'.$deploymentPublicId);
    }

    /**
     * The deployment public ids that have a directory.
     *
     * @return list<string>
     */
    public function directories(): array
    {
        return array_values(array_map(basename(...), $this->disk()->directories(self::ROOT)));
    }

    private function directory(Deployment $deployment): string
    {
        return self::ROOT.'/'.$deployment->public_id;
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
