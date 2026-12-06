<?php

namespace Modules\Apps\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Apps\Enums\Platform;
use Modules\Apps\Models\AppRelease;
use Modules\Identity\Enums\Ability;
use Modules\Identity\Models\Company;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReleaseController
{
    /** The newest build for a platform, with a signed link the hub's download button and the app's updater use. */
    public function latest(Platform $platform): JsonResponse
    {
        $release = AppRelease::latestFor($platform);
        abort_unless($release, 404, 'No release has been published for this platform yet.');

        return response()->json(['data' => $release->toApi()]);
    }

    /** Reached only through a signed link from latest(), so a browser can download without a token. */
    public function download(AppRelease $release): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($release->path), 404);

        return Storage::disk('local')->download($release->path, $release->fileName(), [
            'Content-Type' => $release->platform->mimeType(),
        ]);
    }

    /** Publishes a new build. Group owners and admins only. */
    public function store(Request $request, Platform $platform): JsonResponse
    {
        $request->user()->authorizeIn(Company::parent(), Ability::AppsPublish);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:262144'],
            'version' => ['required', 'string', 'max:30', 'regex:/^\d+\.\d+\.\d+$/'],
            'build_number' => ['required', 'integer', 'min:1', Rule::unique('app_releases')->where('platform', $platform->value)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $release = AppRelease::publish($platform, $data['file'], $data['version'], (int) $data['build_number'], $data['notes'] ?? null, $request->user()->id);

        return response()->json(['data' => $release->toApi()], 201);
    }
}
