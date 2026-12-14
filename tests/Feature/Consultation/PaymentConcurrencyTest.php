<?php

namespace Tests\Feature\Consultation;

use App\Enums\PaymentEventType;
use App\Models\Appointment;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Services\Consultation\ManagePayments;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real-MariaDB races for the payment ledger (gate G-08): a second PHP process tries the same write
 * while THIS process holds the appointment row lock and commits its own. The child must wait, re-read
 * after the lock, and lose with a business error, so a double receipt or a double refund cannot happen.
 */
class PaymentConcurrencyTest extends TestCase
{
    use ConsultsOnline, DatabaseMigrations;

    private Appointment $appointment;

    private User $desk;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('uhc_testing', DB::connection()->getDatabaseName());
        config(['uhc.mfa.enforce' => false]);
        $this->doctor = $this->seedDoctors();
        $day = CarbonImmutable::now('Asia/Kolkata')->addDays(3)->startOfDay();
        while ($day->isWeekend()) {
            $day = $day->addDay();
        }
        $ref = $this->confirmed($this->patient(), $this->doctor, $day->setTime(10, 0)->utc()->toIso8601String());
        $this->appointment = Appointment::where('reference', $ref)->firstOrFail();
        $this->desk = User::factory()->receptionist()->withMfa()->create();
        $this->admin = User::factory()->admin()->withMfa()->create();
    }

    private function payment(): array
    {
        return ['amount_minor' => $this->appointment->fee_minor, 'method' => 'cash'];
    }

    public function test_two_receipts_for_one_appointment_serialize_and_exactly_one_wins(): void
    {
        $out = $this->race(
            'app(App\Services\Consultation\ManagePayments::class)->record(App\Models\User::findOrFail(%d), App\Models\Appointment::findOrFail(%d), %s); echo "PAID";',
            [$this->desk->id, $this->appointment->id, var_export($this->payment(), true)],
            fn () => app(ManagePayments::class)->record($this->desk, $this->appointment, $this->payment()),
        );
        $this->assertStringContainsString('PAYMENT_ALREADY_RECORDED', $out);
        $this->assertSame(1, PaymentEvent::count());
    }

    public function test_two_corrections_of_one_receipt_serialize_and_exactly_one_wins(): void
    {
        $receipt = app(ManagePayments::class)->record($this->desk, $this->appointment, $this->payment());
        $out = $this->race(
            'app(App\Services\Consultation\ManagePayments::class)->correct(App\Models\User::findOrFail(%d), App\Models\PaymentEvent::findOrFail(%d), App\Enums\PaymentEventType::Refunded, "Second admin"); echo "REFUNDED";',
            [$this->admin->id, $receipt->id],
            fn () => app(ManagePayments::class)->correct($this->admin, $receipt, PaymentEventType::Reversed, 'First admin'),
        );
        $this->assertStringContainsString('PAYMENT_NOT_PAID', $out);
        $this->assertSame(['received', 'reversed'], PaymentEvent::orderBy('id')->pluck('type')->map->value->all());
    }

    private function race(string $childCode, array $args, Closure $competing): string
    {
        $c = DB::connection();
        $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'uhc_testing') exit(2);
        echo "ready\n"; flush();
        try { %s } catch (App\Exceptions\ApiException $e) { echo $e->errorCode; }
        PHP;
        $worker = new Process([PHP_BINARY, '-r', sprintf($script, vsprintf($childCode, $args))], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => $c->getName(), 'DB_DATABASE' => $c->getDatabaseName(), 'DB_HOST' => $c->getConfig('host'),
            'DB_PORT' => (string) $c->getConfig('port'), 'DB_USERNAME' => $c->getConfig('username'), 'DB_PASSWORD' => (string) $c->getConfig('password'),
        ]);
        $worker->setTimeout(40);
        try {
            $c->transaction(function () use ($worker, $competing) {
                Appointment::whereKey($this->appointment->id)->lockForUpdate()->firstOrFail();
                $worker->start();
                $this->assertTrue($worker->waitUntil(fn ($type, $out) => str_contains($out, 'ready')));
                usleep(400_000); // let the child reach the lock and block on it
                $competing();
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

            return $worker->getOutput();
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }
}
