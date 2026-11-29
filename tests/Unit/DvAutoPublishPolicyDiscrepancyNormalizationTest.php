<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\DvAutoPublishPolicy;
use Tests\TestCase;

final class DvAutoPublishPolicyDiscrepancyNormalizationTest extends TestCase
{
    public function test_ninguna_with_trailing_period_is_accepted_while_real_notes_remain_blocked(): void
    {
        $policy = app(DvAutoPublishPolicy::class);

        $baseElem = [
            'tipo' => 'EFEMERIDE',
            'titulo' => 'Nace Ronnie Montrose, guitarrista de Montrose y Gamma, un 29 de noviembre de 1947',
            'texto' => str_repeat('El 29 de noviembre de 1947 nació en San Francisco Ronald Douglas Montrose, guitarrista clave del hard rock. ', 2),
            'fuentes' => ['https://en.wikipedia.org/wiki/Ronnie_Montrose'],
            'fuente_primaria' => 'https://en.wikipedia.org/wiki/Ronnie_Montrose',
            'corroboracion' => 'https://calendar.songfacts.com/browse/born-this-day/november/29/',
            'afirmaciones_verificadas' => 'Nacimiento confirmado el 29 de noviembre de 1947.',
            'revision_requerida' => false,
            'motivo_revision' => null,
            'fecha_editorial' => '2026-11-29',
        ];
        $post = new \App\Models\Post([
            'title' => $baseElem['titulo'],
            'slug' => 'nace-ronnie-montrose-1947',
            'status' => 'draft',
            'categories' => ['Hoy en el Rock'],
        ]);
        $imagePath = 'storage/posts/covers/ronnie.jpg';
        $imageCredit = 'Foto: Jim Summaria / Wikimedia Commons (CC BY-SA 3.0)';
        $imageAlt = $baseElem['titulo'];
        $context = [
            'sender_email' => 'dark.vader.agent@gmail.com',
            'is_sender_authenticated' => true,
            'is_local_import' => false,
            'allow_local_auto_publish' => false,
            'timezone' => 'Europe/Madrid',
            'fecha_editorial' => '2026-11-29',
        ];

        // 1. "NINGUNA." con punto final NO debe rechazar una pieza sin discrepancias
        $resClean = $policy->evaluate(
            array_merge($baseElem, ['discrepancias' => 'NINGUNA.']),
            $post,
            $imagePath,
            $imageCredit,
            $imageAlt,
            $context
        );
        $this->assertNotSame(
            "Discrepancias editoriales pendientes de resolución en la investigación: 'NINGUNA.'",
            $resClean['reason'] ?? ''
        );

        // 2. "NINGUNA. La banda no ha confirmado..." SÍ debe seguir bloqueada
        $resNuance = $policy->evaluate(
            array_merge($baseElem, ['discrepancias' => 'NINGUNA. La banda no ha confirmado ni desmentido la salida.']),
            $post,
            $imagePath,
            $imageCredit,
            $imageAlt,
            $context
        );
        $this->assertFalse($resNuance['can_auto_publish']);
        $this->assertStringContainsString('Discrepancias editoriales pendientes', (string) ($resNuance['reason'] ?? ''));

        // 3. Discrepancia real SÍ debe seguir bloqueada
        $resReal = $policy->evaluate(
            array_merge($baseElem, ['discrepancias' => 'Discrepancia entre fuentes sobre el sello discográfico.']),
            $post,
            $imagePath,
            $imageCredit,
            $imageAlt,
            $context
        );
        $this->assertFalse($resReal['can_auto_publish']);
        $this->assertStringContainsString('Discrepancias editoriales pendientes', (string) ($resReal['reason'] ?? ''));
    }
}
