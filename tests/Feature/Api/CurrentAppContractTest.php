<?php

namespace Tests\Feature\Api;

use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsDomain;
use Tests\TestCase;

/**
 * Replays what the deployed Surveyors app (version 2.4.0: util/auth.js, util/database.js and
 * screens/main/services/SyncService.js) sends, in the order it sends it, against the current server.
 * Statements for /api/store-query are covered with the app's own SQL in Tests\Feature\Sync\StoreQueryTest.
 */
class CurrentAppContractTest extends TestCase
{
    use BuildsDomain, RefreshDatabase;

    /** The tables in the app's tableSchemas (util/database.js), in the order it requests them. */
    private const APP_TABLES = [
        'account_levels', 'user_types', 'users', 'client_types', 'charging_schemes', 'clients', 'job_types',
        'client_job_types', 'survey_question_sets', 'schemes', 'installers', 'measures', 'job_statuses',
        'survey_questions', 'outward_postcodes', 'property_inspectors', 'property_inspector_postcodes',
        'property_inspector_qualifications', 'property_inspector_measures', 'jobs', 'job_measures', 'customers',
        'properties', 'client_key_details', 'client_sla_metrics', 'client_measures', 'client_installers',
        'property_inspector_job_types', 'bookings', 'temp_sync_logs', 'completed_jobs', 'completed_job_photos',
        'queued_sms',
    ];

    public function test_a_surveyor_on_the_current_app_can_log_in_verify_sync_upload_and_log_out(): void
    {
        // Never call Vonage from a test.
        config(['services.vonage.key' => '', 'services.vonage.secret' => '']);

        $user = $this->makeInspector(['email' => 'surveyor@example.test']);
        $piId = (int) DB::table('property_inspectors')->where('user_id', $user->id)->value('id');
        $this->makeJob(1, 'NC', ['property_inspector_id' => $piId]);

        // login(): csrf cookie, then email and password.
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $login = $this->postJson('/api/login-api', ['email' => 'surveyor@example.test', 'password' => 'password'])->assertOk();
        $token = $login->json('token');
        $this->assertNotEmpty($token);
        $this->assertSame($user->id, $login->json('user.id'));
        $auth = ['Authorization' => "Bearer {$token}"];

        // sendSMS(): the app sends the inspector id; the server answers with a success message.
        $this->postJson('/api/send-sms', ['id' => $piId], $auth)->assertOk()->assertJson(['status' => 'success']);

        // verifyOTP(): the app reads otp and otp_verified_at and only checks they are not empty.
        $code = app(OtpService::class)->issue($user->id);
        $verified = $this->postJson('/api/verify-otp', ['id' => $piId, 'otp' => $code], $auth)->assertOk();
        $this->assertTrue($verified->json('otp_verified_at'));
        $this->assertNotEmpty($verified->json('otp'));

        // fetchDataAPI(): one request per table, each must be answered with a JSON list.
        foreach (self::APP_TABLES as $table) {
            $response = $this->postJson('/api/fetch-data', ['table' => $table, 'property_inspector_id' => $piId], $auth)->assertOk();
            $body = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : $response->getContent();
            $this->assertIsArray(json_decode($body, true), "fetch-data {$table}");
        }

        // syncToServer(): photo upload as multipart with the field "photo".
        Storage::fake('public');
        $this->post('/api/upload-completed-job-photo', ['photo' => UploadedFile::fake()->image('survey-1.jpg')], $auth + ['Accept' => 'application/json'])
            ->assertOk();
        Storage::disk('public')->assertExists('completed_job_photos/survey-1.jpg');

        // logout(): works with the token and the inspector id.
        $this->postJson('/api/logout-api', ['id' => $piId], $auth)->assertOk()->assertJson(['status' => true]);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_the_columns_the_app_receives_for_jobs_and_bookings_are_unchanged(): void
    {
        $user = $this->makeInspector();
        $piId = (int) DB::table('property_inspectors')->where('user_id', $user->id)->value('id');
        $job = $this->makeJob(1, 'NC', ['property_inspector_id' => $piId, 'job_number' => 'AES0000017758-01']);
        $this->row('bookings', [
            'job_number' => 'AES0000017758', 'booking_outcome' => 'Booked', 'user_id' => $user->id,
            'property_inspector_id' => $piId, 'booking_date' => now(), 'booking_notes' => '',
        ]);
        $auth = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken];

        // The app creates its local table from these names; the app 2.4.0 has no booking_key.
        foreach (['jobs', 'bookings'] as $table) {
            $response = $this->postJson('/api/fetch-data', ['table' => $table, 'property_inspector_id' => $piId], $auth)->assertOk();
            $body = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : $response->getContent();
            $rows = json_decode($body, true);

            $this->assertNotEmpty($rows, $table);
            $this->assertArrayNotHasKey('booking_key', $rows[0], $table);
        }
    }

    public function test_a_wrong_password_gives_the_message_the_login_screen_shows(): void
    {
        $this->makeInspector(['email' => 'surveyor@example.test']);

        $response = $this->postJson('/api/login-api', ['email' => 'surveyor@example.test', 'password' => 'nope'])->assertStatus(422);

        $this->assertNotEmpty($response->json('message'));
    }
}
