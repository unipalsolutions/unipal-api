<?php

namespace Modules\Apps\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Apps\Enums\Platform;

/** One build of the internal app, stored on the private disk and handed out through short-lived signed links. */
#[Fillable(['platform', 'version', 'build_number', 'notes'])]
class AppRelease extends Model
{
    use HasUlids;

    /** Signed download links stay valid this long: enough to start a download, too short to pass around. */
    public const LINK_MINUTES = 30;

    protected function casts(): array
    {
        return ['platform' => Platform::class, 'build_number' => 'integer', 'size' => 'integer'];
    }

    public static function latestFor(Platform $platform): ?self
    {
        return static::where('platform', $platform)->orderByDesc('build_number')->first();
    }

    public static function publish(Platform $platform, UploadedFile|string $file, string $version, int $build, ?string $notes, ?string $userId): self
    {
        $source = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $release = new self(['platform' => $platform, 'version' => $version, 'build_number' => $build, 'notes' => $notes]);
        $release->path = "releases/{$platform->value}/unipal-{$version}+{$build}.{$platform->extension()}";
        $release->size = filesize($source);
        $release->sha256 = hash_file('sha256', $source);
        $release->uploaded_by = $userId;

        $stream = fopen($source, 'r');
        Storage::disk('local')->put($release->path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        $release->save();

        return $release;
    }

    public function downloadUrl(): string
    {
        return URL::temporarySignedRoute('apps.download', now()->addMinutes(self::LINK_MINUTES), ['release' => $this->id]);
    }

    public function fileName(): string
    {
        return "UniPal-{$this->version}.{$this->platform->extension()}";
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'platform' => $this->platform->value,
            'version' => $this->version,
            'build_number' => $this->build_number,
            'size' => $this->size,
            'sha256' => $this->sha256,
            'notes' => $this->notes,
            'published_at' => $this->created_at->toIso8601String(),
            'download_url' => $this->downloadUrl(),
            'download_expires_at' => now()->addMinutes(self::LINK_MINUTES)->toIso8601String(),
        ];
    }
}
