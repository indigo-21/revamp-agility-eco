<?php

namespace Tests\Feature\Config;

use App\Http\Controllers\PropertyInspectorController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

class NoEnvOutsideConfigTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    public function test_env_is_only_read_in_config(): void
    {
        $offenders = [];

        foreach (['app', 'routes', 'resources/views'] as $directory) {
            foreach (File::allFiles(base_path($directory)) as $file) {
                if (preg_match('/(?<![A-Za-z0-9_>:])env\(/', $file->getContents())) {
                    $offenders[] = $directory.'/'.$file->getRelativePathname();
                }
            }
        }

        // env() returns null once the config is cached.
        $this->assertSame([], $offenders);
    }

    public function test_qr_url_has_one_trailing_slash(): void
    {
        config(['app.url' => 'https://x.test/']);
        $this->actingAs($this->makeInspector());
        QrCode::shouldReceive('size->generate')->once()->with('{"url": "https://x.test/"}')->andReturn('qr');

        app(PropertyInspectorController::class)->piDashboard();
    }

    public function test_former_env_values_come_from_config(): void
    {
        $this->assertArrayHasKey('employer', config('app'));
        $this->assertArrayHasKey('force_https', config('app'));
    }
}
