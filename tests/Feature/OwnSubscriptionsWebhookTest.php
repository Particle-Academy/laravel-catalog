<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookReceived;
use Laravel\Cashier\Http\Controllers\WebhookController;

/**
 * The README tells an app with its own `subscriptions` table to extend Cashier's
 * webhook controller. This runs the controller printed there, not a copy of it.
 */
class OwnSubscriptionsFirm extends Model
{
    use Billable;

    public $timestamps = false;

    protected $table = 'firms';

    protected $guarded = [];
}

function documentedWebhookController(): string
{
    $readme = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/../../README.md'));
    expect(preg_match('/^class StripeWebhookController extends WebhookController\n[{].*?^[}]$/ms', $readme, $found))->toBe(1);
    if (! class_exists('DocumentedWebhook\StripeWebhookController', false)) {
        eval('namespace DocumentedWebhook; use '.WebhookController::class.'; '.$found[0]);
    }

    return 'DocumentedWebhook\StripeWebhookController';
}

beforeEach(function (): void {
    config()->set('cashier.webhook.secret', 'whsec_test');
    config()->set('cashier.webhook.tolerance', 300);
    $this->customerModel = Cashier::$customerModel;
    Cashier::useCustomerModel(OwnSubscriptionsFirm::class);

    Schema::create('firms', function (Blueprint $table): void {
        $table->id();
        $table->string('stripe_id')->nullable();
        $table->timestamp('trial_ends_at')->nullable();
    });
    // The app's own table: none of Cashier's columns.
    Schema::create('subscriptions', function (Blueprint $table): void {
        $table->id();
        $table->string('plan');
    });
    OwnSubscriptionsFirm::create(['stripe_id' => 'cus_1']);

    Route::post('cashier-as-it-is', [WebhookController::class, 'handleWebhook']);
    Route::post('documented', [documentedWebhookController(), 'handleWebhook']);

    $this->received = [];
    Event::listen(WebhookReceived::class, function (WebhookReceived $event): void {
        $this->received[] = $event->payload['type'];
    });
});

afterEach(function (): void {
    Cashier::useCustomerModel($this->customerModel);
});

function sendStripeEvent(object $test, string $path, string $type, string $secret = 'whsec_test')
{
    $object = $type === 'customer.deleted'
        ? ['id' => 'cus_1']
        : ['id' => 'sub_1', 'customer' => 'cus_1', 'status' => 'active', 'items' => ['data' => [
            ['id' => 'si_1', 'quantity' => 1, 'price' => ['id' => 'price_1', 'product' => 'prod_1']],
        ]]];
    $body = (string) json_encode(['id' => 'evt_1', 'type' => $type, 'data' => ['object' => $object]]);
    $time = time();

    return $test->call('POST', $path, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret),
    ], content: $body);
}

$events = ['customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted', 'customer.deleted'];

it('fails with Cashier\'s own controller, after the listener has run', function (string $type): void {
    sendStripeEvent($this, 'cashier-as-it-is', $type)->assertStatus(500);

    expect($this->received)->toBe([$type]);
})->with($events);

it('works with the documented controller and leaves the app\'s table alone', function (string $type): void {
    sendStripeEvent($this, 'documented', $type)->assertOk();

    expect($this->received)->toBe([$type])
        ->and(Schema::getColumnListing('subscriptions'))->toBe(['id', 'plan'])
        ->and(DB::table('subscriptions')->count())->toBe(0);
})->with($events);

it('still refuses a wrong signature', function (): void {
    sendStripeEvent($this, 'documented', 'customer.subscription.created', 'whsec_other')->assertForbidden();

    expect($this->received)->toBe([]);
});
