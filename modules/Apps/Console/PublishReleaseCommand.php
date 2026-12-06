<?php

namespace Modules\Apps\Console;

use Illuminate\Console\Command;
use Modules\Apps\Enums\Platform;
use Modules\Apps\Models\AppRelease;

/** Publishes a build from the server, e.g. after copying the APK over SSH. */
class PublishReleaseCommand extends Command
{
    protected $signature = 'unipal:release
        {platform : android, windows or macos}
        {file : Path to the built file (.apk, .exe, .dmg)}
        {--app-version= : Version name, e.g. 1.2.0}
        {--build= : Build number, higher than the last one}
        {--notes= : What changed}';

    protected $description = 'Publish a build of the internal app for the hub download button';

    public function handle(): int
    {
        $platform = Platform::tryFrom($this->argument('platform'));
        $file = $this->argument('file');
        $version = (string) $this->option('app-version');
        $build = (int) $this->option('build');

        if (! $platform || ! is_file($file) || ! preg_match('/^\d+\.\d+\.\d+$/', $version) || $build < 1) {
            $this->error('Give a platform, an existing file, --app-version=1.2.0 and --build=N.');

            return self::FAILURE;
        }
        $latest = AppRelease::latestFor($platform);
        if ($latest && $build <= $latest->build_number) {
            $this->error("Build must be higher than {$latest->build_number} ({$latest->version}).");

            return self::FAILURE;
        }

        $release = AppRelease::publish($platform, $file, $version, $build, $this->option('notes'), null);
        $this->info("Published {$platform->value} {$release->version} (build {$release->build_number}), ".round($release->size / 1048576, 1).' MB.');

        return self::SUCCESS;
    }
}
