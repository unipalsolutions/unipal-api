<?php

namespace Modules\Apps\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Enums\CompanyRole;
use Tests\TestCase;

class ReleaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_group_admins_publish_and_any_signed_in_user_downloads_through_a_signed_link(): void
    {
        $this->actingAsMember('group', CompanyRole::Admin);
        $this->post('/v1/apps/android/releases', [
            'file' => UploadedFile::fake()->createWithContent('app-release.apk', 'apk-bytes'),
            'version' => '1.0.0',
            'build_number' => 1,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->actingAsMember('tax', CompanyRole::Member);
        $url = $this->getJson('/v1/apps/android/latest')
            ->assertOk()
            ->assertJsonPath('data.version', '1.0.0')
            ->assertJsonPath('data.sha256', hash('sha256', 'apk-bytes'))
            ->json('data.download_url');

        $this->get($url)->assertOk()->assertDownload('UniPal-1.0.0.apk');
        $this->get('/v1/apps/releases/'.basename(dirname(parse_url($url, PHP_URL_PATH))).'/download')->assertForbidden();
    }

    public function test_members_of_a_company_cannot_publish_and_builds_must_go_up(): void
    {
        $this->actingAsMember('tax', CompanyRole::Owner);
        $this->post('/v1/apps/android/releases', [
            'file' => UploadedFile::fake()->create('a.apk', 10), 'version' => '1.0.0', 'build_number' => 1,
        ], ['Accept' => 'application/json'])->assertForbidden();

        $this->actingAsMember('group', CompanyRole::Owner);
        $this->post('/v1/apps/android/releases', ['file' => UploadedFile::fake()->create('a.apk', 10), 'version' => '1.0.0', 'build_number' => 3], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/v1/apps/android/releases', ['file' => UploadedFile::fake()->create('a.apk', 10), 'version' => '1.0.1', 'build_number' => 3], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('build_number');
        $this->getJson('/v1/apps/ios/latest')->assertNotFound();
    }
}
