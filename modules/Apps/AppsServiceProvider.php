<?php

namespace Modules\Apps;

use App\Support\ModuleServiceProvider;
use Modules\Apps\Console\PublishReleaseCommand;

/** Builds of the internal app (unipal-apps) and the download links the hub hands out. */
class AppsServiceProvider extends ModuleServiceProvider
{
    protected function bootModule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PublishReleaseCommand::class]);
        }
    }
}
