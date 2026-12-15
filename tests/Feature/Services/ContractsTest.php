<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Services\ClientServices\Defaults\LocalDeliverablePublisher;
use Mebron\Timesheet\Services\ClientServices\Defaults\LocalDocumentStore;
use Mebron\Timesheet\Services\ClientServices\Defaults\NullClientDirectory;
use Mebron\Timesheet\Tests\RecordsFixture;
use Mebron\Timesheet\TimesheetServiceProvider;

function contractsClient(): Client
{
    $client = new Client;
    $client->forceFill(['name' => 'Acme', 'code' => 'ACME', 'type' => 'external'])->save();

    return $client;
}

it('resolves the default implementations when bindings are null', function (): void {
    expect(app(ClientDirectory::class))->toBeInstanceOf(NullClientDirectory::class)
        ->and(app(DocumentStore::class))->toBeInstanceOf(LocalDocumentStore::class)
        ->and(app(DeliverablePublisher::class))->toBeInstanceOf(LocalDeliverablePublisher::class);
});

it('resolves a configured class when a binding is set', function (): void {
    config()->set('timesheet.services.bindings.client_directory', ContractsAltDirectory::class);

    expect(app(ClientDirectory::class))->toBeInstanceOf(ContractsAltDirectory::class);
});

it('throws from the null directory resolve', function (): void {
    $directory = new NullClientDirectory;

    expect($directory->search('x'))->toBe([])
        ->and(iterator_to_array($directory->all()))->toBe([])
        ->and(fn () => $directory->resolve(1, new User))
        ->toThrow(DomainException::class, 'No client directory is configured.');
});

it('validates document types configuration', function (mixed $value): void {
    config()->set('timesheet.services.document_types', $value);
    $provider = app()->getProvider(TimesheetServiceProvider::class);

    expect(fn () => $provider->boot(config(), app(Illuminate\Contracts\Auth\Access\Gate::class)))
        ->toThrow(InvalidArgumentException::class, '[timesheet.services]');
})->with([[['' => 'Label']], [['pan' => '']], [[0 => 'List']], ['nope']]);

it('computes document validity', function (): void {
    $date = CarbonImmutable::parse('2026-06-01');

    expect((new ClientDocumentData('1', 'pan', 'PAN', null, null))->isValidOn($date))->toBeTrue()
        ->and((new ClientDocumentData('1', 'pan', 'PAN', $date, null))->isValidOn($date))->toBeTrue()
        ->and((new ClientDocumentData('1', 'pan', 'PAN', $date->subDay(), null))->isValidOn($date))->toBeFalse();
});

it('stores documents on the configured disk and lists them with signed urls', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        Storage::fake('local');
        config()->set('timesheet.services.document_types', ['pan' => 'PAN card']);
        $client = contractsClient();
        $actor = $fixture->employee();
        $store = app(DocumentStore::class);

        expect($store->types())->toBe(['pan' => 'PAN card']);

        $reference = $store->store($client, 'pan', UploadedFile::fake()->create('pan.pdf', 5), CarbonImmutable::parse('2027-01-31'), $actor);
        $documents = $store->forClient($client);

        expect($documents)->toHaveCount(1)
            ->and($documents[0]->reference)->toBe($reference)
            ->and($documents[0]->type)->toBe('pan')
            ->and($documents[0]->expiresOn?->toDateString())->toBe('2027-01-31')
            ->and($documents[0]->url)->toContain('signature=');

        $path = DB::table('timesheet_client_documents')->value('path');
        expect($path)->toStartWith('timesheet/clients/'.$client->getKey().'/');
        Storage::disk('local')->assertExists($path);
        expect(fn () => $store->store($client, 'bogus', UploadedFile::fake()->create('x.pdf', 1), null, $actor))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        $fixture->down();
    }
});

it('serves signed file urls only to permitted actors', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        Storage::fake('local');
        config()->set('timesheet.services.document_types', ['pan' => 'PAN card']);
        $client = contractsClient();
        $contact = $fixture->employee();
        $manager = $fixture->employee();
        $outsider = $fixture->employee();
        DB::table('timesheet_client_contacts')->insert(['client_id' => $client->getKey(), 'user_id' => $contact->getKey()]);
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));

        $store = app(DocumentStore::class);
        $store->store($client, 'pan', UploadedFile::fake()->create('pan.pdf', 5), null, $manager);
        $url = $store->forClient($client)[0]->url;

        $this->actingAs($outsider)->get($url)->assertForbidden();
        $this->actingAs($manager)->get($url)->assertOk();
        $this->actingAs($contact)->get($url)->assertOk();

        $unsigned = preg_replace('/\?.*/', '', (string) $url);
        $this->actingAs($manager)->get($unsigned)->assertForbidden();

        $publisher = app(DeliverablePublisher::class);
        $hidden = $publisher->publish($client, UploadedFile::fake()->create('r.pdf', 5), 'Return', false, $manager);
        $shown = $publisher->publish($client, UploadedFile::fake()->create('s.pdf', 5), 'Summary', true, $manager);

        expect($publisher->url($hidden))->toContain('signature=')
            ->and($publisher->url('garbage'))->toBeNull();

        expect(strlen($hidden))->toBeLessThanOrEqual(255)->and(strlen($shown))->toBeLessThanOrEqual(255);

        $download = $this->actingAs($manager)->get($publisher->url($shown));
        $download->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($download->headers->get('Content-Disposition'))->toStartWith('attachment');

        $this->actingAs($contact)->get($publisher->url($hidden))->assertForbidden();
        $this->actingAs($contact)->get($publisher->url($shown))->assertOk();
        $this->actingAs($manager)->get($publisher->url($hidden))->assertOk();
        $this->actingAs($outsider)->get($publisher->url($shown))->assertForbidden();
    } finally {
        $fixture->down();
    }
});

final class ContractsAltDirectory implements ClientDirectory
{
    public function search(string $term, int $limit = 50): array
    {
        return [];
    }

    public function resolve(string|int $hostKey, Authenticatable $actor): Client
    {
        throw new DomainException('alt');
    }

    public function all(): iterable
    {
        return [];
    }
}
