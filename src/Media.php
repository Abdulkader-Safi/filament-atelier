<?php

declare(strict_types=1);

namespace Safi\Atelier;

use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Safi\Atelier\Filament\Pages\PageEditor;

/**
 * Blocks store an image as the path the upload returned. Turning that into a
 * URL is the renderer's job, not each Blade view's, or twelve views end up
 * with twelve slightly different versions of it.
 */
class Media
{
    /**
     * What an image field accepts, and the extension each is stored with.
     *
     * No SVG: it can carry script, and it runs when the file is opened directly.
     */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    /**
     * Limit an upload field to real images. Use it in place of `->image()`.
     *
     * Checked while saving because the builder never validates its form, so
     * the accepted types alone only stop the browser. The extension comes from
     * the file's contents: the uploaded name is the client's word, and
     * `photo.php` with a GIF header passes a type check.
     */
    public static function images(FileUpload $field): FileUpload
    {
        return $field
            ->acceptedFileTypes(array_keys(self::TYPES))
            ->getUploadedFileNameForStorageUsing(
                fn (TemporaryUploadedFile $file): string => Str::random(40).'.'.self::TYPES[$file->getMimeType()],
            )
            ->saveUploadedFileUsing(
                fn (FileUpload $component, TemporaryUploadedFile $file): ?string => isset(self::TYPES[$file->getMimeType()])
                    ? $component->saveUploadedFile($file)
                    : null,
            );
    }

    /** A file upload field wired to the configured disk. */
    public static function upload(string $name, string $label): FileUpload
    {
        return static::images(FileUpload::make($name))
            ->label($label)
            ->disk(config('atelier.media.disk'))
            ->directory(config('atelier.media.directory'))
            ->visibility('public')
            ->deleteUploadedFileUsing(function (mixed $file, mixed $livewire): void {
                // Removing a file runs BaseFileUpload::deleteUploadedFile(),
                // which is renderless and writes component state directly, so
                // the editor's updated hook never fires. Without this the tree
                // keeps the old path, the preview still shows the image and
                // publishing puts it back on the live page.
                if ($livewire instanceof PageEditor) {
                    $livewire->updatedData();
                }

                // Filament only deletes the stored file when this callback is
                // set. Every removed or replaced image used to stay on the
                // disk with nothing referencing it. A temporary upload is
                // already gone by the time we get here.
                if (is_string($file) && filled($file)) {
                    Storage::disk(config('atelier.media.disk'))->delete($file);
                }
            });
    }

    /**
     * Path to URL. Passes through anything that is already a URL.
     *
     * Takes mixed on purpose. Filament's FileUpload holds an array keyed by
     * uuid while editing and stores [] when empty, so a block attribute is
     * not reliably a string. Every block view goes through here, so the
     * unwrapping belongs here rather than in nine Blade files.
     */
    public static function url(mixed $path): ?string
    {
        if (is_array($path)) {
            $path = reset($path) ?: null;
        }

        if (! is_string($path) || blank($path)) {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://', '//', 'data:'])) {
            return $path;
        }

        return Storage::disk(config('atelier.media.disk'))->url($path);
    }
}
