<?php

namespace Tests\Feature;

use App\Models\IncidentReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReportNotificationLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public static function reviewChannels(): array
    {
        return ['Online' => ['online', 'reports.index'], 'LoRa' => ['lora', 'lora-reports.index']];
    }

    #[DataProvider('reviewChannels')]
    public function test_admin_notification_login_retains_the_exact_older_report_review(string $channel, string $route): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true, 'password' => 'NotificationPass123!']);
        $oldest = $this->report($channel, 1);
        foreach (range(2, 16) as $number) {
            $this->report($channel, $number);
        }
        $url = route($route, ['review' => $oldest->id]);

        $this->get($url)->assertRedirect(route('admin.login'))->assertSessionHas('url.intended', $url);
        $this->get(route('admin.login'))->assertOk()->assertSessionHas('url.intended', $url);
        $this->from(route('admin.login'))->post(route('admin.login.store'), [
            'identity' => $admin->email, 'password' => 'IncorrectPass123!',
        ])->assertRedirect(route('admin.login'))->assertSessionHasErrors('identity')->assertSessionHas('url.intended', $url);
        $this->assertGuest();

        $this->post(route('admin.login.store'), [
            'identity' => $admin->email, 'password' => 'NotificationPass123!',
        ])->assertRedirect($url)->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($admin);

        $response = $this->get($url)->assertOk();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);

        if ($channel === 'online') {
            $this->assertSame($oldest->id, $response->viewData('reviewReport')->id);
            $this->assertFalse($response->viewData('reports')->contains('id', $oldest->id), 'Older notification target stays outside the latest-three feed.');
            $targets = $xpath->query('//template[@data-online-review-on-load]');
            $this->assertCount(1, $targets);
            $this->assertStringStartsWith($oldest->report_code, $targets->item(0)->getAttribute('data-report-title'));
        } else {
            $this->assertSame($oldest->id, $response->viewData('reports')->first()->id);
            $targets = $xpath->query('//*[@data-report-open-on-load]');
            $this->assertCount(1, $targets);
            $this->assertSame((string) $oldest->id, $targets->item(0)->getAttribute('data-report-id'));
        }
        $this->assertStringContainsString('Notification incident '.$channel.' 1.', $targets->item(0)->textContent);
        $this->assertSame('received', $oldest->fresh()->status, 'Opening a notification does not acknowledge the report.');
    }

    public function test_normal_civilian_report_entry_keeps_the_civilian_login(): void
    {
        foreach ([[], ['review' => '']] as $parameters) {
            $url = route('reports.index', $parameters);
            $this->get($url)->assertRedirect(route('login'))->assertSessionHas('url.intended', $url);
        }
        $this->get(route('lora-reports.index'))->assertRedirect(route('admin.login'));
    }

    #[DataProvider('reviewChannels')]
    public function test_guest_json_review_requests_still_require_authentication(string $channel, string $route): void
    {
        $this->getJson(route($route, ['review' => 123]))->assertUnauthorized();
    }

    #[DataProvider('reviewChannels')]
    public function test_admin_portal_rejects_civilian_credentials_after_a_notification_redirect(string $channel, string $route): void
    {
        $civilian = User::factory()->create(['role' => 'civilian', 'is_admin' => false, 'password' => 'CivilianPass123!', 'account_verified_at' => now()]);
        $url = route($route, ['review' => 123]);
        $this->get($url)->assertRedirect(route('admin.login'));
        $this->from(route('admin.login'))->post(route('admin.login.store'), [
            'identity' => $civilian->email, 'password' => 'CivilianPass123!',
        ])->assertRedirect(route('admin.login'))->assertSessionHasErrors('identity');
        $this->assertGuest();
    }

    public function test_a_review_parameter_does_not_expose_another_civilians_report_or_lora_history(): void
    {
        $civilian = User::factory()->create(['role' => 'civilian', 'is_admin' => false, 'account_verified_at' => now()]);
        $private = $this->report('online', 1);
        $this->actingAs($civilian)->get(route('reports.index', ['review' => $private->id]))
            ->assertOk()->assertDontSee($private->report_code)->assertDontSee('data-online-review-on-load', false)
            ->assertViewHas('reviewReport', null);
        $this->get(route('lora-reports.index', ['review' => $private->id]))->assertRedirect(route('dashboard'));
        $this->getJson(route('lora-reports.index', ['review' => $private->id]))->assertForbidden();
    }

    private function report(string $channel, int $number): IncidentReport
    {
        return IncidentReport::query()->create([
            'report_code' => 'NOTIFICATION-'.strtoupper($channel).'-'.$number,
            'reporter_name' => 'Synthetic notification witness', 'incident_type' => 'Road Accident',
            'description' => 'Notification incident '.$channel.' '.$number.'.', 'location_text' => 'Synthetic test road',
            'status' => 'received', 'severity' => 'Minor', 'transmission_type' => $channel,
            'channel' => $channel === 'lora' ? 'LoRa Mesh' : 'Internet',
            'lora_sender_id' => $channel === 'lora' ? 'NODE_2' : null,
            'created_at' => now()->subMinutes(100 - $number),
        ]);
    }
}
