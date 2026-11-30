<?php

/** Isolated HTTP benchmark fixtures. Never run against an application database. */
declare(strict_types=1);
use App\Models\IncidentReport;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$appDirectory = realpath($argv[1] ?? '');
$fixtureDirectory = realpath($argv[2] ?? '');
if (! $appDirectory || ! $fixtureDirectory || getenv('APP_ENV') !== 'performance'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || ! str_contains(str_replace('\\', '/', $fixtureDirectory), '/tool/runtime/performance/')) {
    throw new RuntimeException('An isolated performance environment is required.');
}
$database = str_replace('\\', '/', (string) getenv('DB_DATABASE'));
if ($database !== str_replace('\\', '/', $fixtureDirectory).'/database.sqlite'
    || file_exists($database)) {
    throw new RuntimeException('A new, disposable fixture database is required.');
}
touch($database);
require $appDirectory.'/vendor/autoload.php';
$app = require $appDirectory.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('performance') || config('database.default') !== 'sqlite'
    || str_replace('\\', '/', (string) config('database.connections.sqlite.database')) !== $database) {
    throw new RuntimeException('Application isolation checks failed.');
}
Artisan::call('migrate', ['--force' => true]);
DB::statement('PRAGMA journal_mode=WAL');
DB::statement('PRAGMA busy_timeout=5000');

$password = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$hash = Hash::make($password);
$accounts = [];
$now = now();
$image = imagecreatetruecolor(640, 480);
$background = imagecolorallocate($image, 190, 205, 220);
imagefill($image, 0, 0, $background);
imagejpeg($image, $fixtureDirectory.'/synthetic-scene.jpg', 85);
imagedestroy($image);
$selfieHash = hash_file('sha256', $fixtureDirectory.'/synthetic-scene.jpg');

for ($index = 1; $index <= 55; $index++) {
    $admin = $index <= 5;
    $user = User::query()->create([
        'name' => 'SYNTHETIC '.($admin ? 'Admin ' : 'Civilian ').$index,
        'email' => 'benchmark-'.$index.'@example.invalid', 'password' => $hash,
        'role' => $admin ? 'admin' : 'civilian', 'is_admin' => $admin,
        'email_verified_at' => $now, 'account_verified_at' => $now,
    ]);
    $account = ['role' => $admin ? 'admin' : 'civilian', 'email' => $user->email, 'password' => $password];
    if (! $admin) {
        $proof = Str::random(64);
        $submission = (string) Str::uuid();
        DB::table('face_liveness_challenges')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id,
            'purpose' => 'report', 'blink_count' => 2, 'selfie_hash' => $selfieHash,
            'proof_hash' => hash('sha256', $proof), 'submission_id' => $submission,
            'verified_at' => $now, 'created_at' => $now, 'expires_at' => $now->copy()->addHour(),
        ]);
        $account += ['proof' => $proof, 'submission_id' => $submission];
        $rows = [];
        for ($reportIndex = 1; $reportIndex <= 10; $reportIndex++) {
            $rows[] = [
                'report_code' => 'SYNTHETIC-'.$index.'-'.$reportIndex, 'reported_by' => $user->id,
                'reporter_name' => $user->name, 'incident_type' => 'Road Accident',
                'status' => 'received', 'severity' => null, 'channel' => 'Internet',
                'transmission_type' => 'online', 'location_text' => 'LOCAL BENCHMARK ONLY',
                'description' => 'Synthetic benchmark fixture. No real emergency.',
                'ai_source' => 'text_review', 'ai_status' => 'needs_review',
                'created_at' => $now->copy()->subHours(2), 'updated_at' => $now,
            ];
        }
        IncidentReport::query()->insert($rows);
    }
    $accounts[] = $account;
}
for ($index = 1; $index <= 100; $index++) {
    IncidentReport::query()->create([
        'report_code' => 'SYNTHETIC-LORA-'.$index, 'reporter_name' => 'SYNTHETIC Sender',
        'incident_type' => 'Road Accident', 'status' => 'received', 'severity' => null,
        'channel' => 'LoRa Mesh', 'transmission_type' => 'lora',
        'location_text' => 'LOCAL BENCHMARK ONLY', 'description' => 'Synthetic radio fixture. No real emergency.',
        'lora_sender_id' => 'NODE_2', 'lora_sequence' => 'BENCH-'.$index,
        'lora_incident_landmark' => 'SYNTHETIC benchmark landmark',
        'ai_source' => 'text_review', 'ai_status' => 'needs_review',
        'created_at' => $now->copy()->subHours(2),
    ]);
}
file_put_contents($fixtureDirectory.'/accounts.private.json', json_encode($accounts, JSON_THROW_ON_ERROR));
echo "Prepared 5 synthetic admins, 50 synthetic civilians and 600 reports in a disposable database.\n";
