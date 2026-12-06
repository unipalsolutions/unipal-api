<?php

namespace Modules\Apps\Enums;

/** Platforms the internal app (unipal-apps) is built for and handed out from the hub. */
enum Platform: string
{
    case Android = 'android';
    case Windows = 'windows';
    case MacOs = 'macos';

    public function extension(): string
    {
        return match ($this) {
            self::Android => 'apk',
            self::Windows => 'exe',
            self::MacOs => 'dmg',
        };
    }

    public function mimeType(): string
    {
        return match ($this) {
            self::Android => 'application/vnd.android.package-archive',
            default => 'application/octet-stream',
        };
    }
}
