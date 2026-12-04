<?php

declare(strict_types=1);

use App\Domain\Settings\Services\StoreSettingsService;
use App\Domain\Settings\Support\PublicStoreContact;
use App\Domain\Shared\Enums\RoleSlug;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DemoStoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DemoStoreSeeder::class);
});

function contactAdmin(): User
{
    $user = User::factory()->create(['email' => 'contact-admin@misturafeminina.com.br', 'is_active' => true]);
    $user->roles()->sync([Role::query()->where('slug', RoleSlug::Admin->value)->firstOrFail()->id]);

    return $user;
}

test('placeholder institutional data never reaches the public storefront', function (): void {
    app(StoreSettingsService::class)->setMany([
        'cnpj' => '00.000.000/0001-00 (A definir antes da publicação)',
        'address' => 'Endereço comercial a definir no backoffice',
        'email' => 'atendimento@misturafeminina.local',
        'phone' => '(11) 0000-0000',
        'whatsapp_number' => '5511900000000',
    ], 'storefront', true);

    $settings = $this->getJson('/api/v1/storefront/bootstrap')->assertOk()->json('data.settings');

    expect($settings['cnpj'])->toBe('')
        ->and($settings['address'])->toBe('')
        ->and($settings['email'])->toBe('')
        ->and($settings['phone'])->toBe('')
        ->and($settings['whatsapp_number'])->toBe('');
});

test('real institutional data is normalized for the storefront', function (): void {
    app(StoreSettingsService::class)->setMany([
        'cnpj' => '11222333000181',
        'address' => 'Rua das Flores, 100 - Centro, São Paulo/SP',
        'email' => 'Suporte@MisturaFemina.com.br',
        'phone' => '1133334444',
        'whatsapp_number' => '(11) 98123-4567',
    ], 'storefront', true);

    $settings = $this->getJson('/api/v1/storefront/bootstrap')->assertOk()->json('data.settings');

    expect($settings['cnpj'])->toBe('11.222.333/0001-81')
        ->and($settings['address'])->toBe('Rua das Flores, 100 - Centro, São Paulo/SP')
        ->and($settings['email'])->toBe('suporte@misturafeminina.com.br')
        ->and($settings['phone'])->toBe('(11) 3333-4444')
        ->and($settings['whatsapp_number'])->toBe('5511981234567');
});

test('admin cannot save placeholder contact data but can clear it', function (): void {
    $this->actingAs(contactAdmin());

    $this->putJson('/api/v1/admin/settings/store', [
        'cnpj' => '00.000.000/0001-00',
        'email' => 'atendimento@misturafeminina.local',
        'phone' => '(11) 0000-0000',
    ])->assertStatus(422)->assertJsonValidationErrors(['cnpj', 'email', 'phone']);

    $this->putJson('/api/v1/admin/settings/store', [
        'cnpj' => '',
        'email' => 'contato@misturafeminina.com.br',
        'address' => '',
    ])->assertOk();
});

test('cnpj check digits are validated', function (): void {
    expect(PublicStoreContact::isValidCnpj('11222333000181'))->toBeTrue()
        ->and(PublicStoreContact::isValidCnpj('11222333000182'))->toBeFalse()
        ->and(PublicStoreContact::isValidCnpj('00000000000100'))->toBeFalse();
});
