<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Talent;
use App\Models\TalentMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MuroDelRockRedesignTest extends TestCase
{
    use RefreshDatabase;

    private function createTalent(array $overrides = []): Talent
    {
        return Talent::create(array_merge([
            'band_name' => 'Banda Test ' . uniqid(),
            'email' => 'banda' . uniqid() . '@example.com',
            'password' => bcrypt('secret123'),
            'plan' => 'pro',
            'subscription_status' => 'active',
            'is_hidden' => false,
            'is_featured' => false,
            'country' => 'España',
            'bio' => 'Banda de rock independiente.',
            'interacts' => 10,
        ], $overrides));
    }

    public function test_public_muro_supports_reliable_filters_sorting_and_excludes_hidden_and_demo_bands(): void
    {
        $visible = $this->createTalent([
            'band_name' => 'Volcán Eléctrico',
            'country' => 'México',
            'plan' => 'pro',
            'is_featured' => true,
            'interacts' => 45,
            'instagram_url' => 'https://instagram.com/volcan',
        ]);
        TalentMedia::create([
            'talent_id' => $visible->id,
            'type' => 'mp3',
            'status' => 'approved',
            'is_exclusive' => false,
            'title' => 'Tema 1',
            'filename' => 'tema1.mp3',
            'backblaze_key' => 'talents/demo/tema1.mp3',
            'mime_type' => 'audio/mpeg',
            'size' => 1024000,
            'url' => 'https://example.com/tema1.mp3',
        ]);

        $otherCountry = $this->createTalent([
            'band_name' => 'Río Salvaje',
            'country' => 'Argentina',
            'plan' => 'free',
            'interacts' => 90,
        ]);

        $hidden = $this->createTalent([
            'band_name' => 'Banda Oculta',
            'is_hidden' => true,
        ]);

        // Public catalog excludes hidden & demo bands
        $res = $this->get(route('talents.explore'));
        $res->assertOk()
            ->assertSee('Volcán Eléctrico')
            ->assertSee('Río Salvaje')
            ->assertDontSee('Banda Oculta')
            ->assertDontSee('Sombras del Sur (Demo)')
            ->assertSee('45 interacciones')
            ->assertSee('https://example.com/tema1.mp3')
            ->assertSee('https://instagram.com/volcan')
            ->assertSee('¿Tienes una banda?')
            ->assertSee(route('talents.register'), false);

        // Filter by country + has_audio
        $this->get(route('talents.explore', ['country' => 'México', 'has_audio' => 1]))
            ->assertOk()
            ->assertSee('Volcán Eléctrico')
            ->assertDontSee('Río Salvaje');

        // Popular sort puts Río Salvaje (90 interacts) before Volcán (45) in main catalog
        $this->get(route('talents.explore', ['sort' => 'popular']))
            ->assertOk()
            ->assertViewHas('talents', function ($paginator) use ($otherCountry): bool {
                $first = $paginator->items()[0] ?? null;

                return $first !== null && $first->id === $otherCountry->id;
            });
    }

    public function test_demo_preview_is_restricted_to_admins_and_creates_no_db_records(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $nonAdmin = User::factory()->create(['is_admin' => false, 'is_conductor' => true]);

        $this->get(route('admin.muro.preview'))->assertRedirect(route('admin.login'));
        $this->actingAs($nonAdmin)->get(route('admin.muro.preview'))->assertForbidden();

        $beforeCount = Talent::count();
        $response = $this->actingAs($admin)->get(route('admin.muro.preview'));
        $response->assertOk()
            ->assertSee('Vista previa restringida (Demostración)')
            ->assertSee('Sombras del Sur (Demo)')
            ->assertSee('Mente Fugaz (Demo)')
            ->assertSee('Vista previa (Demo)')
            ->assertSee('Instagram de demostración')
            ->assertSee('assets/dev/audio/sample.mp3')
            ->assertSee('muro-del-rock-banner.png')
            ->assertSee('dark-background.webp')
            ->assertSee('data-muro-mosaic', false)
            ->assertSee('muro-mosaic-grid', false)
            ->assertSee('muro-card-reveal-text', false)
            ->assertSee('muro-card-bio-static', false)
            ->assertSee('tabindex="0"', false)
            ->assertDontSee('items-stretch', false)
            ->assertDontSee('headers/muro-del-rock-header.jpg')
            ->assertDontSee('ROCKNET');

        // Verify demo preview filters (country + has_audio excludes Spanish band without audio)
        $this->actingAs($admin)
            ->get(route('admin.muro.preview', ['country' => 'España', 'has_audio' => 1]))
            ->assertOk()
            ->assertSee('Sombras del Sur (Demo)')
            ->assertDontSee('Desierto Líquido (Demo)')
            ->assertDontSee('Mente Fugaz (Demo)');

        // Verify list view keeps list layout without mosaic
        $this->actingAs($admin)
            ->get(route('admin.muro.preview', ['sort' => 'popular', 'view' => 'list']))
            ->assertOk()
            ->assertSee('Nómada Eléctrico (Demo)')
            ->assertSee('space-y-4', false)
            ->assertDontSee('data-muro-mosaic', false);

        $this->assertSame($beforeCount, Talent::count());
    }

    public function test_populares_tab_is_hidden_when_no_interaction_data_exists(): void
    {
        $this->createTalent([
            'band_name' => 'Banda Sin Interacciones',
            'interacts' => 0,
        ]);

        $response = $this->get(route('talents.explore'));
        $response->assertOk()
            ->assertSee('Banda Sin Interacciones')
            ->assertSee('Recientes')
            ->assertDontSee('sort=popular', false);
    }
}
