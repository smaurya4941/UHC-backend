<?php

namespace Tests\Feature;

use App\Models\DoctorProfile;
use App\Models\User;
use App\Services\Doctors\ChangeDoctor;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ScheduleConcurrencyTest extends TestCase
{
    // A second PHP process must see committed fixtures.
    use DatabaseMigrations;

    public function test_waiting_schedule_writer_rereads_version_under_the_profile_lock(): void
    {
        $connection = DB::connection();
        $this->assertSame('uhc_testing', $connection->getDatabaseName());
        $doctor = User::factory()->doctor()->create();
        $profile = DoctorProfile::create(['user_id' => $doctor->id, 'slug' => 'race-demo', 'legal_name' => 'Demo']);
        $interval = ['starts_at' => '09:00', 'ends_at' => '10:00', 'allows_online' => true, 'allows_in_clinic' => false];
        $payload = ['version' => 1, 'weekday' => 1, 'intervals' => [$interval]];
        $child = <<<'PHP'
        require 'vendor/autoload.php';
        $app=require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'uhc_testing') exit(2);
        $profile=App\Models\DoctorProfile::where('slug','race-demo')->firstOrFail();
        $actor=$profile->user;
        echo "ready\n"; flush();
        try {
            app(App\Services\Doctors\ChangeDoctor::class)->run($actor,$profile,'schedule',['version'=>1,'weekday'=>1,'intervals'=>[]]);
            exit(3);
        } catch(App\Exceptions\ApiException $e) {
            echo $e->errorCode;
            exit($e->errorCode==='STALE_VERSION'?0:4);
        }
        PHP;
        $env = ['APP_ENV' => 'testing', 'DB_DATABASE' => $connection->getDatabaseName(), 'DB_CONNECTION' => $connection->getName(),
            'DB_HOST' => $connection->getConfig('host'), 'DB_PORT' => (string) $connection->getConfig('port'), 'DB_USERNAME' => $connection->getConfig('username'), 'DB_PASSWORD' => (string) $connection->getConfig('password')];
        $worker = new Process([PHP_BINARY, '-r', $child], base_path(), $env);
        $worker->setTimeout(20);
        try {
            $connection->transaction(function () use ($doctor, $profile, $payload, $worker) {
                DoctorProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
                $worker->start();
                $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')));
                app(ChangeDoctor::class)->run($doctor, $profile, 'schedule', $payload);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('STALE_VERSION', $worker->getOutput());
            $this->assertSame(2, (int) $profile->fresh()->version);
            $this->assertSame(1, $profile->weekly()->count());
            $this->assertDatabaseCount('audit_logs', 1);
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }
}
