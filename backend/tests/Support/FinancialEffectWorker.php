<?php

use App\Domains\Booking\Services\AuditService;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\UnresolvedFinancialEffect;
use App\Domains\Payment\Jobs\ExpirePendingBookingsJob;
use App\Domains\Payment\Listeners\ConfirmBookingOnPayment;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Services\DeterministicPaymentGateway;
use App\Domains\Payment\Services\LedgerService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

[, $paymentId, $chargeId, $label] = $_SERVER['argv'];
$operation = $_SERVER['argv'][4] ?? 'charge';
$decisionTime = $_SERVER['argv'][5] ?? null;

foreach ([
    'APP_ENV' => 'testing',
    'APP_CONFIG_CACHE' => sys_get_temp_dir() . '/financial-effect-worker-' . uniqid() . '.php',
    'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => 'bookly-test-postgres',
    'DB_PORT' => '5432',
    'DB_DATABASE' => 'bookly_test',
    'DB_USERNAME' => 'bookly_test',
    'DB_PASSWORD' => '',
    'DB_URL' => '',
] as $name => $value) {
    putenv($name . '=' . $value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$identity = DB::selectOne('select current_database() as db, current_user as usr');
if ($identity->db !== 'bookly_test' || $identity->usr !== 'bookly_test') {
    throw new RuntimeException('Refusing a financial effect race outside the disposable test database.');
}

DB::selectOne('select set_config(?, ?, false)', ['application_name', $label]);
DB::statement("SET lock_timeout = '30s'");
$payment = Payment::findOrFail((int) $paymentId);
$capture = new ChargeFacts($chargeId, $payment->stripe_payment_intent_id, $payment->amount, $payment->currency, 'platform', false);
if ($decisionTime !== null) {
    Carbon::setTestNow(Carbon::parse($decisionTime));
}
Bus::fake();

try {
    if ($operation === 'expire') {
        app(ExpirePendingBookingsJob::class)->handle(app(AuditService::class), new DeterministicPaymentGateway);
        echo 'expiry-completed' . PHP_EOL;
    } elseif ($operation === 'confirm') {
        $resolved = app(ConfirmBookingOnPayment::class)->confirmVerifiedCapture($payment, $capture);
        echo $resolved ? "capture-disposed\n" : "capture-unresolved\n";
    } else {
        $ledger = app(LedgerService::class);
        $effect = $operation === 'refund'
            ? $ledger->recordVerifiedRefund($payment, new RefundFacts(
                're_' . $chargeId, $chargeId, $capture->paymentIntentId, 2500, $capture->currency, 'platform', false, 'succeeded',
            ))
            : $ledger->recordVerifiedCharge($payment, $capture);
        echo 'effect:' . $effect->id . PHP_EOL;
    }
} catch (UnresolvedFinancialEffect $exception) {
    echo 'unresolved:' . $exception->getMessage() . PHP_EOL;
}
