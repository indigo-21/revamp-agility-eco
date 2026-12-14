<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsDomain;
use Tests\Support\GrantsNavigation;
use Tests\TestCase;

class PageAssetsTest extends TestCase
{
    use BuildsDomain, GrantsNavigation, RefreshDatabase;

    private function page(string $link): string
    {
        $user = $this->makeUser();
        $this->grant($user, $link);

        return $this->actingAs($user)->get("/{$link}")->assertOk()->getContent();
    }

    public function test_export_libraries_load_only_where_excel_or_pdf_buttons_exist(): void
    {
        $this->assertStringNotContainsString('pdfmake', $this->page('booking-exception'));
        $this->assertStringContainsString('pdfmake', $this->page('reminder-exception'));
        $this->assertStringContainsString('pdfmake', $this->page('client-configuration'));
    }

    public function test_our_scripts_carry_a_version(): void
    {
        $this->assertMatchesRegularExpression('#assets/js/global/server-table\.js\?v=\d+#', $this->page('booking-exception'));
    }

    public function test_login_background_is_small(): void
    {
        $path = public_path('assets/images/login-bg.jpg');

        $this->assertLessThan(400 * 1024, filesize($path));
        $this->assertSame(1920, getimagesize($path)[0]);
        $this->assertMatchesRegularExpression('#login-bg\.jpg\?v=\d+#', $this->get('/login')->assertOk()->getContent());
    }
}
