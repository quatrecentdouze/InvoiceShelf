<?php

use App\Domains\Accounts\Models\CompanySetting;
use App\Domains\Accounts\Models\User;
use App\Domains\Metadata\Contracts\CustomFieldValueWriter;
use App\Domains\Metadata\Models\CustomField;
use App\Domains\Metadata\Models\CustomFieldValue;
use App\Domains\Money\Models\Currency;
use App\Domains\Money\Models\ExchangeRateLog;
use App\Domains\Sales\Jobs\GenerateInvoicePdfJob;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\InvoiceItem;
use App\Domains\Taxation\Models\Tax;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/**
 * Saving an invoice writes its header, lines, taxes, custom field answers and
 * exchange rate log one after the other. Whichever of those fails, the request
 * answers with an error, so none of them may stay behind.
 */
beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->companyId = $user->companies()->first()->id;
    $this->withHeaders(['company' => $this->companyId]);
    Sanctum::actingAs($user, ['*']);

    // Priced in a currency other than the company's, so a rate is logged too.
    CompanySetting::setSettings([
        'currency' => Currency::query()->whereKeyNot(1)->value('id'),
    ], $this->companyId);

    $this->field = CustomField::factory()->create([
        'company_id' => $this->companyId,
        'model_type' => 'Invoice',
        'type' => 'Input',
    ]);

    Queue::fake();
});

function rollbackPayload(CustomField $field): array
{
    return Invoice::factory()->raw([
        'items' => InvoiceItem::factory()->count(2)->raw(),
        'taxes' => [Tax::factory()->raw()],
        'customFields' => [['id' => $field->id, 'value' => 'new answer']],
    ]);
}

function storedInvoiceRows(): array
{
    return collect([Invoice::class, InvoiceItem::class, Tax::class, CustomFieldValue::class, ExchangeRateLog::class])
        ->mapWithKeys(fn (string $model) => [
            $model => $model::query()->orderBy('id')->get()->map->getRawOriginal()->all(),
        ])
        ->all();
}

/** Make the nth row of a model written from here on fail. */
function failOnWrite(string $model, int $nth): void
{
    $written = 0;

    $model::saving(function () use (&$written, $nth): void {
        if (++$written === $nth) {
            throw new RuntimeException('write failed');
        }
    });
}

dataset('failing write', [
    'the first line' => [InvoiceItem::class, 1],
    'a later line' => [InvoiceItem::class, 2],
    'a tax' => [Tax::class, 1],
    'a custom field answer' => [CustomFieldValue::class, 1],
]);

test('a failed create leaves nothing behind', function (string $model, int $nth) {
    $payload = rollbackPayload($this->field);
    $before = storedInvoiceRows();
    failOnWrite($model, $nth);

    postJson('api/v1/invoices', $payload)->assertInternalServerError();

    expect(storedInvoiceRows())->toEqual($before);
    Queue::assertNotPushed(GenerateInvoicePdfJob::class);
})->with('failing write');

test('a failed update leaves the invoice as it was', function (string $model, int $nth) {
    $invoice = Invoice::factory()->sent()->hasItems(2)->hasTaxes(1)->create();
    app(CustomFieldValueWriter::class)
        ->attach($invoice, [['id' => $this->field->id, 'value' => 'old answer']]);

    $payload = rollbackPayload($this->field);
    $before = storedInvoiceRows();
    failOnWrite($model, $nth);

    putJson("api/v1/invoices/{$invoice->id}", $payload)->assertInternalServerError();

    expect(storedInvoiceRows())->toEqual($before);
    Queue::assertNotPushed(GenerateInvoicePdfJob::class);
})->with('failing write');
