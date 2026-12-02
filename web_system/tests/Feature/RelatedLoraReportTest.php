<?php

namespace Tests\Feature;

use App\Models\IncidentReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RelatedLoraReportTest extends TestCase
{
    use RefreshDatabase;

    private int $reportNumber = 0;

    public function test_admin_suggestions_find_wording_near_both_receipt_times_without_changing_report_or_ack_state(): void
    {
        config()->set('lora_related_reports.candidate_limit_per_side', 1);
        $admin = $this->admin();
        $center = CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC');
        $selected = $this->report([
            'lora_sender_id' => 'NODE_4', 'lora_sequence' => 'NODE_4-700',
            'reporter_name' => 'Aida', 'latitude' => 10.100000, 'longitude' => 124.900000,
            'lora_incident_landmark' => 'Municipal Hall Bridge',
            'description' => 'Blue motorcycle overturned beside the school gate, rider trapped.',
            'transmitted_at' => $center, 'created_at' => $center,
            'lora_verification' => 'unverified', 'lora_verification_notes' => null,
            'lora_ack_queued_at' => null, 'lora_ack_delivered_at' => null,
        ]);
        $before = $this->report([
            'lora_sender_id' => 'NODE_5', 'lora_sequence' => 'NODE_5-701',
            'reporter_name' => 'Ben', 'latitude' => 10.200000, 'longitude' => 124.800000,
            'lora_incident_landmark' => 'Municipal Hall Bridge',
            'description' => 'Motorcycle overturned beside school gate; rider trapped near entrance.',
            'transmitted_at' => $center->subMinutes(35), 'created_at' => $center->subMinutes(35),
        ]);
        $after = $this->report([
            'lora_sender_id' => 'NODE_6', 'lora_sequence' => 'NODE_6-702',
            'reporter_name' => 'Cora', 'lora_incident_landmark' => 'Municipal Hall Bridge',
            'description' => 'Motorcycle overturned beside school gate and rider trapped.',
            'transmitted_at' => $center->addMinutes(45), 'created_at' => $center->addMinutes(45),
        ]);
        $outside = $this->report([
            'lora_sender_id' => 'NODE_7', 'lora_sequence' => 'NODE_7-703',
            'lora_incident_landmark' => 'Municipal Hall Bridge',
            'description' => 'Motorcycle overturned beside school gate, rider trapped.',
            'transmitted_at' => $center->subHours(25), 'created_at' => $center->subHours(25),
        ]);
        $online = $this->report([
            'transmission_type' => 'online', 'channel' => 'Internet',
            'lora_incident_landmark' => 'Municipal Hall Bridge',
            'description' => 'Motorcycle overturned beside school gate, rider trapped.',
            'transmitted_at' => $center->subMinutes(15), 'created_at' => $center->subMinutes(15),
        ]);

        $this->actingAs($admin)->get(route('lora-reports.related', $selected))
            ->assertOk()
            ->assertJsonPath('state', 'matches')
            ->assertJsonPath('search_window.hours_before_and_after', 24)
            ->assertJsonPath('candidate_sampled', 2)
            ->assertJsonCount(2, 'candidates')
            ->assertJsonFragment(['report_code' => $before->report_code])
            ->assertJsonFragment(['report_code' => $after->report_code])
            ->assertJsonMissing(['report_code' => $outside->report_code])
            ->assertJsonMissing(['report_code' => $online->report_code])
            ->assertJsonFragment(['origin_node' => 'NODE_5'])
            ->assertJsonFragment(['reporter_name' => 'Ben'])
            ->assertJsonFragment(['location_text' => 'Node site'])
            ->assertJsonFragment(['landmark' => 'Municipal Hall Bridge'])
            ->assertJsonFragment(['description' => $before->description])
            ->assertJsonFragment(['reasons' => [
                'Landmark wording overlaps in: municipal, hall, bridge.',
                'Description terms overlap in: motorcycle, overturned, beside, school, gate, rider, trapped.',
                'Both server receipt/record times are inside the selected search window; delivery timing is not incident timing.',
            ]])
            ->assertHeader('Cache-Control', 'no-store, private');

        $fresh = $selected->fresh();
        $this->assertSame('received', $fresh->status);
        $this->assertSame('unverified', $fresh->lora_verification);
        $this->assertNull($fresh->lora_verification_notes);
        $this->assertNull($fresh->lora_ack_queued_at);
        $this->assertNull($fresh->lora_ack_delivered_at);
    }

    public function test_generic_words_and_matching_node_or_reporter_name_do_not_create_a_suggestion(): void
    {
        $admin = $this->admin();
        $center = CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC');
        $selected = $this->report([
            'reporter_name' => 'Same Self-Declared Name', 'lora_sender_id' => 'NODE_4',
            'lora_sequence' => 'NODE_4-800', 'latitude' => 10.1, 'longitude' => 124.9,
            'lora_incident_landmark' => 'South Road', 'description' => 'Accident help',
            'transmitted_at' => $center, 'created_at' => $center,
        ]);
        $this->report([
            'reporter_name' => 'Same Self-Declared Name', 'lora_sender_id' => 'NODE_4',
            'lora_sequence' => 'NODE_4-801', 'latitude' => 10.1, 'longitude' => 124.9,
            'lora_incident_landmark' => 'North Pier', 'description' => 'Help accident',
            'transmitted_at' => $center->addMinute(), 'created_at' => $center->addMinute(),
        ]);

        $this->actingAs($admin)->get(route('lora-reports.related', $selected))
            ->assertOk()
            ->assertJsonPath('state', 'empty')
            ->assertJsonCount(0, 'candidates')
            ->assertJsonPath('message', 'No related reports found in the selected search window. Review this report on its own evidence.');
    }

    public function test_identical_descriptions_remain_two_reports_and_do_not_claim_independent_witnesses(): void
    {
        $admin = $this->admin();
        $center = CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC');
        $description = 'Motorcycle overturned beside the school gate and rider trapped.';
        $selected = $this->report([
            'lora_sender_id' => 'NODE_4', 'lora_sequence' => 'NODE_4-850',
            'lora_incident_landmark' => 'School Gate', 'description' => $description,
            'transmitted_at' => $center, 'created_at' => $center,
        ]);
        $separate = $this->report([
            'lora_sender_id' => 'NODE_5', 'lora_sequence' => 'NODE_5-851',
            'lora_incident_landmark' => 'School Gate', 'description' => $description,
            'transmitted_at' => $center->addMinutes(2), 'created_at' => $center->addMinutes(2),
        ]);

        $this->actingAs($admin)->get(route('lora-reports.related', $selected))
            ->assertOk()
            ->assertJsonPath('state', 'matches')
            ->assertJsonCount(1, 'candidates')
            ->assertJsonFragment(['report_code' => $separate->report_code])
            ->assertJsonFragment(['description' => $description])
            ->assertJsonFragment(['message' => 'These separate submissions may describe the same incident. Similarity does not confirm the event or show that witnesses are independent.']);
        $this->assertDatabaseCount('incident_reports', 2);
    }

    public function test_compare_shows_negation_numbers_missing_details_and_escapes_untrusted_original_text(): void
    {
        $admin = $this->admin();
        $center = CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC');
        $selected = $this->report([
            'lora_sender_id' => 'NODE_4', 'lora_sequence' => 'NODE_4-900',
            'lora_incident_landmark' => 'Bridge 7',
            'description' => 'Motorcycle rider was not trapped beside bridge 7 <script>alert(1)</script>',
            'transmitted_at' => $center, 'created_at' => $center,
        ]);
        $candidate = $this->report([
            'lora_sender_id' => 'NODE_5', 'lora_sequence' => 'NODE_5-901',
            'lora_incident_landmark' => 'Bridge 7',
            'description' => 'Motorcycle rider was trapped beside bridge 7.',
            'latitude' => null, 'longitude' => null,
            'transmitted_at' => $center->addMinutes(8), 'created_at' => $center->addMinutes(8),
        ]);

        $this->actingAs($admin)->get(route('lora-reports.compare', [$selected, $candidate]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($selected->report_code)
            ->assertSee($candidate->report_code)
            ->assertSee('Negation wording differs')
            ->assertSee('not', false)
            ->assertSee('7')
            ->assertSee('reports came through different origin nodes')
            ->assertSee('Registered origin-node coordinates not configured.')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_missing_receipt_time_reports_insufficient_information_and_falls_back_to_server_record_time(): void
    {
        $admin = $this->admin();
        $selected = $this->report([
            'description' => 'Motorcycle rider near the bridge.', 'lora_incident_landmark' => 'Bridge Road',
            'transmitted_at' => null, 'created_at' => null,
        ]);
        DB::table('incident_reports')->where('id', $selected->id)->update(['created_at' => null]);
        $selected->refresh();
        $this->actingAs($admin)->get(route('lora-reports.related', $selected))
            ->assertOk()->assertJsonPath('state', 'insufficient_information')
            ->assertJsonPath('search_window.selected_receipt_label', 'Server receipt time not recorded')
            ->assertJsonCount(0, 'candidates');

        $candidate = $this->report([
            'description' => 'Motorcycle rider near the bridge.', 'lora_incident_landmark' => 'Bridge Road',
            'transmitted_at' => null, 'created_at' => CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC'),
        ]);
        $selected->forceFill([
            'transmitted_at' => CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC'),
            'created_at' => CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC'),
        ])->save();

        $this->get(route('lora-reports.compare', [$selected, $candidate]))
            ->assertOk()->assertSee('Server record creation time; separate receipt time not recorded');
    }

    public function test_guest_non_admin_online_and_hard_deleted_reports_are_not_accessible_to_analysis(): void
    {
        $selected = $this->report([
            'lora_incident_landmark' => 'Bridge Road',
            'description' => 'Motorcycle rider trapped near the bridge.',
        ]);
        $candidate = $this->report([
            'lora_incident_landmark' => 'Bridge Road',
            'description' => 'Motorcycle rider trapped beside the bridge.',
        ]);
        $online = $this->report([
            'transmission_type' => 'online', 'channel' => 'Internet',
        ]);

        $this->get(route('lora-reports.related', $selected))->assertRedirect(route('admin.login'));
        $responder = User::factory()->create(['role' => 'responder', 'is_admin' => false]);
        $this->actingAs($responder)->get(route('lora-reports.related', $selected))->assertRedirect(route('dashboard'));
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('lora-reports.related', $online))->assertNotFound();
        $this->get(route('lora-reports.compare', [$selected, $online]))->assertNotFound();

        $candidate->delete();
        $this->get(route('lora-reports.related', $selected))->assertOk()->assertJsonCount(0, 'candidates');
        $this->get(route('lora-reports.compare', [$selected, $candidate]))->assertNotFound();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_admin' => true]);
    }

    private function report(array $overrides = []): IncidentReport
    {
        $number = ++$this->reportNumber;
        $time = CarbonImmutable::parse('2026-11-25 10:00:00', 'UTC')->addMinutes($number);

        return IncidentReport::query()->create(array_replace([
            'report_code' => 'LORA-RELATED-'.$number,
            'reporter_name' => 'Field sender '.$number,
            'incident_type' => 'Road Accident',
            'severity' => 'Serious',
            'status' => 'received',
            'channel' => 'LoRa Mesh',
            'transmission_type' => 'lora',
            'location_text' => 'Node site',
            'latitude' => 10.0,
            'longitude' => 124.0,
            'description' => 'Motorcycle rider near the bridge.',
            'lora_sender_id' => 'NODE_2',
            'lora_sequence' => 'NODE_2-'.$number,
            'lora_gateway_id' => 'NODE_1',
            'lora_incident_landmark' => 'Bridge Road',
            'created_at' => $time,
            'updated_at' => $time,
        ], $overrides));
    }
}
