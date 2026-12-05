<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EmailPostSanitizedMeta;
use App\Models\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HomeNewsBlocksSeparationTest extends TestCase
{
    use RefreshDatabase;

    private function createPostWithMeta(array $postData, ?array $metaData = null): Post
    {
        $defaults = [
            'status' => 'published',
            'is_published' => true,
            'published_at' => now()->subHour(),
            'featured_image' => 'https://cdn.example.test/cover.jpg',
            'excerpt' => 'Resumen editorial limpio de prueba para validar la portada.',
            'content' => [['type' => 'paragraph', 'value' => 'Cuerpo editorial limpio de prueba.']],
            'categories' => ['Noticias Rock'],
        ];

        $post = Post::create(array_merge($defaults, $postData));

        if ($metaData !== null) {
            EmailPostSanitizedMeta::create(array_merge([
                'post_id' => $post->id,
                'source_message_id' => 'msg-' . $post->id . '-' . uniqid(),
                'sources' => '[]',
                'security_status' => 'passed',
                'is_embargo_active' => false,
            ], $metaData));
        }

        return $post->fresh('sanitizedMeta');
    }

    public function test_home_separates_darth_vader_upper_block_3_plus_2_and_approved_promotional_lower_block(): void
    {
        Cache::flush();

        // 6 noticias de Darth Vader en Noticias Rock (deben salir solo las 5 más recientes: 3 + 2)
        for ($i = 1; $i <= 6; $i++) {
            $this->createPostWithMeta([
                'title' => "Noticia Darth Vader #{$i}",
                'slug' => "noticia-dv-{$i}",
                'published_at' => now()->subMinutes(70 - ($i * 10)),
                'author_email' => null,
                'source_subject' => "[DV-1] Noticia Darth Vader #{$i}",
                'categories' => ['Noticias Rock'],
            ], [
                'sender_email' => Post::DARTH_VADER_EMAIL,
                'batch_id' => 'DV-20261202-01',
                'element_id' => sprintf('DV-20261202-01-E%02d', $i),
                'security_status' => 'passed',
            ]);
        }

        // Efeméride de Darth Vader (NO debe entrar en Noticias Rock ni en Últimas noticias)
        $this->createPostWithMeta([
            'title' => 'Efeméride de Darth Vader',
            'slug' => 'efemeride-dv',
            'published_at' => now()->subMinute(),
            'source_subject' => '[DV-1] Efeméride de Darth Vader',
            'categories' => ['Hoy en el Rock'],
        ], [
            'sender_email' => Post::DARTH_VADER_EMAIL,
            'batch_id' => 'DV-20261202-01',
            'element_id' => 'DV-20261202-01-F01',
            'security_status' => 'passed',
        ]);

        // Post manual sin procedencia Darth Vader en Noticias Rock (NO debe entrar en ninguno de los dos bloques)
        $this->createPostWithMeta([
            'title' => 'Nota Manual Sin Vader',
            'slug' => 'nota-manual-sin-vader',
            'published_at' => now()->subSeconds(30),
            'author_email' => null,
            'source_subject' => null,
            'categories' => ['Noticias Rock'],
        ]);

        // Correo promocional externo APROBADO editorialmente (SÍ debe entrar en bloque inferior)
        $this->createPostWithMeta([
            'title' => 'Banda Indie Estrena Disco Promocional',
            'slug' => 'banda-indie-estrena-disco',
            'published_at' => now()->subMinutes(15),
            'author_email' => 'press@rockagency.example',
            'source_subject' => 'PRESS RELEASE: Banda Indie Estrena Disco',
            'categories' => ['General'],
        ], [
            'sender_email' => 'press@rockagency.example',
            'batch_id' => null,
            'security_status' => 'passed',
        ]);

        // Segundo correo promocional externo APROBADO editorialmente (SÍ debe entrar en bloque inferior)
        $this->createPostWithMeta([
            'title' => 'Gira Europea de Metal Alternativo',
            'slug' => 'gira-europea-metal-alternativo',
            'published_at' => now()->subMinutes(20),
            'author_email' => 'promo@labelrock.example',
            'source_subject' => 'Gira Europea de Metal Alternativo',
            'categories' => ['Lanzamientos'],
        ], [
            'sender_email' => 'promo@labelrock.example',
            'batch_id' => null,
            'security_status' => 'passed',
        ]);

        // Correo promocional con título equivalente a Noticia Darth Vader #6 (NO debe repetirse abajo)
        $this->createPostWithMeta([
            'title' => 'Noticia Darth Vader #6!',
            'slug' => 'promo-duplicada-dv-6',
            'published_at' => now()->subMinutes(5),
            'author_email' => 'promo@duplicada.example',
            'source_subject' => 'Noticia Darth Vader #6',
            'categories' => ['General'],
        ], [
            'sender_email' => 'promo@duplicada.example',
            'batch_id' => null,
            'security_status' => 'passed',
        ]);

        // Correo promocional NO aprobado todavía (needs_review -> NO debe salir)
        $this->createPostWithMeta([
            'title' => 'Promo Pendiente De Revision',
            'slug' => 'promo-pendiente-revision',
            'published_at' => now()->subMinutes(2),
            'author_email' => 'promo@pending.example',
            'source_subject' => 'Promo Pendiente',
            'categories' => ['General'],
        ], [
            'sender_email' => 'promo@pending.example',
            'security_status' => 'needs_review',
        ]);

        // Correo interno editorial@sevenrockradio.com (NO es promocional externo -> NO debe salir abajo)
        $this->createPostWithMeta([
            'title' => 'Comunicado Interno Editorial',
            'slug' => 'comunicado-interno-editorial',
            'published_at' => now()->subMinutes(3),
            'author_email' => 'editorial@sevenrockradio.com',
            'source_subject' => 'Comunicado Interno',
            'categories' => ['General'],
        ], [
            'sender_email' => 'editorial@sevenrockradio.com',
            'security_status' => 'passed',
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $noticiasRock = $response->viewData('noticiasRock');
        $lowerPosts = $response->viewData('posts');

        // Bloque superior: exactamente 5 noticias de Darth Vader (#6 a #2)
        $this->assertCount(5, $noticiasRock);
        $this->assertSame([
            'Noticia Darth Vader #6',
            'Noticia Darth Vader #5',
            'Noticia Darth Vader #4',
            'Noticia Darth Vader #3',
            'Noticia Darth Vader #2',
        ], $noticiasRock->pluck('title')->all());

        // Bloque inferior: exclusivamente los 2 correos promocionales aprobados y no duplicados
        $this->assertCount(2, $lowerPosts);
        $this->assertSame([
            'Banda Indie Estrena Disco Promocional',
            'Gira Europea de Metal Alternativo',
        ], array_column($lowerPosts, 'title'));

        // Verificar clases de diseño 3+2 y de no-duplicación de descripciones en los dos bloques
        $html = $response->getContent();
        $this->assertStringContainsString('id="noticias-rock"', $html);
        $this->assertStringContainsString('id="ultimas-noticias-blog"', $html);
        $response->assertSee('home-news-card--compact', false);
        $response->assertSee('home-news-card--has-reveal', false);
        $response->assertSee('home-news-card-excerpt-static', false);

        // Verificar que ninguno de los excluidos aparece en los dos bloques de noticias
        $upperAndLowerIds = array_merge(
            $noticiasRock->pluck('id')->all(),
            array_column($lowerPosts, 'id')
        );
        $this->assertCount(7, array_unique($upperAndLowerIds));
        $this->assertNotContains('Nota Manual Sin Vader', $noticiasRock->pluck('title')->all());
        $this->assertNotContains('Nota Manual Sin Vader', array_column($lowerPosts, 'title'));
        $this->assertNotContains('Promo Pendiente De Revision', array_column($lowerPosts, 'title'));
        $this->assertNotContains('Comunicado Interno Editorial', array_column($lowerPosts, 'title'));
    }

    public function test_home_preserves_legitimate_historical_promotional_posts_while_excluding_non_musical_and_unverified_spam(): void
    {
        Cache::flush();

        // 5 noticias de Darth Vader arriba
        for ($i = 1; $i <= 5; $i++) {
            $this->createPostWithMeta([
                'title'        => "Solo Vader #{$i}",
                'slug'         => "solo-vader-{$i}",
                'published_at' => now()->subMinutes(60 - ($i * 5)),
                'author_email' => Post::DARTH_VADER_EMAIL,
                'categories'   => ['Noticias Rock'],
            ]);
        }

        // Histórico promocional musical legítimo (sin sanitizedMeta, con imagen y agencia musical) -> SÍ debe salir
        $this->createPostWithMeta([
            'title'          => 'BARN HOOKER — Larry live at L Ampérage',
            'slug'           => 'barn-hooker-larry-live',
            'published_at'   => now()->subDays(10),
            'author_email'   => 'contact@vvisionagency.com',
            'source_subject' => 'BARN HOOKER — Larry live at L Ampérage',
            'featured_image' => 'https://cdn.example.test/barn-hooker.jpg',
            'categories'     => ['General'],
        ]);

        // Correo técnico no musical (wpbeginner) -> NO debe salir
        $this->createPostWithMeta([
            'title'          => 'Can ChatGPT manage your WordPress website?',
            'slug'           => 'chatgpt-wordpress',
            'published_at'   => now()->subDays(2),
            'author_email'   => 'support@wpbeginner.com',
            'featured_image' => 'https://cdn.example.test/wp.jpg',
            'categories'     => ['General'],
        ]);

        // Respuesta automática (Re:) -> NO debe salir
        $this->createPostWithMeta([
            'title'          => 'Re: ¡Tu contenido ya ha sido publicado! - Seven Rock Radio',
            'slug'           => 're-tu-contenido-publicado',
            'published_at'   => now()->subDays(1),
            'author_email'   => 'ironbackstage@gmail.com',
            'featured_image' => 'https://cdn.example.test/re.jpg',
            'categories'     => ['General'],
        ]);

        // Correo histórico sin portada -> NO debe salir
        $this->createPostWithMeta([
            'title'          => 'Correo Historico Sin Imagen',
            'slug'           => 'correo-historico-sin-imagen',
            'published_at'   => now()->subDays(1),
            'author_email'   => 'promo@agenciamusical.example',
            'featured_image' => null,
            'categories'     => ['General'],
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $this->assertCount(5, $response->viewData('noticiasRock'));
        $lowerPosts = $response->viewData('posts');
        $this->assertCount(1, $lowerPosts);
        $this->assertSame(['BARN HOOKER — Larry live at L Ampérage'], array_column($lowerPosts, 'title'));
        $response->assertSee('id="ultimas-noticias-blog"', false);
    }

    public function test_home_hides_lower_block_without_cross_filling_when_no_promotional_posts_qualify(): void
    {
        Cache::flush();

        // Solo existen noticias de Darth Vader y correos no musicales
        for ($i = 1; $i <= 5; $i++) {
            $this->createPostWithMeta([
                'title'        => "Unico Vader #{$i}",
                'slug'         => "unico-vader-{$i}",
                'published_at' => now()->subMinutes(60 - ($i * 5)),
                'author_email' => Post::DARTH_VADER_EMAIL,
                'categories'   => ['Noticias Rock'],
            ]);
        }

        $this->createPostWithMeta([
            'title'          => 'Meet HeyGen Voice',
            'slug'           => 'meet-heygen-voice',
            'published_at'   => now()->subMinutes(5),
            'author_email'   => 'no_reply@email.heygen.com',
            'featured_image' => 'https://cdn.example.test/heygen.jpg',
            'categories'     => ['General'],
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $this->assertCount(5, $response->viewData('noticiasRock'));
        $this->assertSame([], $response->viewData('posts'));
        $response->assertSee('id="noticias-rock"', false);
        $response->assertDontSee('id="ultimas-noticias-blog"', false);
        $response->assertDontSee('Leer artículo &rarr;', false);
    }

    public function test_promotional_post_categorized_as_noticias_rock_appears_in_lower_block_by_provenance(): void
    {
        Cache::flush();

        // 1 noticia de Darth Vader en bloque superior
        $this->createPostWithMeta([
            'title'        => 'Noticia Oficial Vader',
            'slug'         => 'noticia-oficial-vader',
            'published_at' => now()->subMinutes(10),
            'author_email' => Post::DARTH_VADER_EMAIL,
            'categories'   => ['Noticias Rock'],
        ]);

        // Noticia promocional histórica clasificada en "Noticias Rock" (sin sanitizedMeta)
        $this->createPostWithMeta([
            'title'          => 'Promocional Clasificada En Noticias Rock',
            'slug'           => 'promocional-en-noticias-rock',
            'published_at'   => now()->subMinutes(5),
            'author_email'   => 'info@inverse.fi',
            'featured_image' => 'https://cdn.example.test/inverse.jpg',
            'categories'     => ['Noticias Rock'],
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $this->assertSame(['Noticia Oficial Vader'], $response->viewData('noticiasRock')->pluck('title')->all());
        $this->assertSame(['Promocional Clasificada En Noticias Rock'], array_column($response->viewData('posts'), 'title'));
        $this->assertSame([], $response->viewData('carouselPosts'));
        $response->assertDontSee('id="latest-news-carousel"', false);
    }

    public function test_lower_blog_renders_three_main_plus_up_to_twelve_unique_carousel_posts_with_working_links(): void
    {
        Cache::flush();

        // 5 noticias superiores de Darth Vader
        for ($i = 1; $i <= 5; $i++) {
            $this->createPostWithMeta([
                'title'        => "Vader Titular #{$i}",
                'slug'         => "vader-titular-{$i}",
                'published_at' => now()->subMinutes(100 - $i),
                'author_email' => Post::DARTH_VADER_EMAIL,
                'categories'   => ['Noticias Rock'],
            ], [
                'sender_email'    => Post::DARTH_VADER_EMAIL,
                'batch_id'        => 'DV-CAROUSEL-01',
                'element_id'      => sprintf('DV-CAROUSEL-01-E%02d', $i),
                'security_status' => 'passed',
            ]);
        }

        // 18 noticias promocionales válidas (#18 más reciente .. #1 más antigua)
        $promoPosts = [];
        for ($i = 1; $i <= 18; $i++) {
            $promoPosts[] = $this->createPostWithMeta([
                'title'          => sprintf('Lanzamiento Rock Promo #%02d', $i),
                'slug'           => sprintf('lanzamiento-rock-promo-%02d', $i),
                'excerpt'        => sprintf('Resumen breve promocional exclusivo #%02d del lanzamiento de rock.', $i),
                'published_at'   => now()->subHours(20 - $i),
                'author_email'   => 'press@agency-rock.example',
                'source_subject' => sprintf('Release #%02d', $i),
                'featured_image' => "https://cdn.example.test/promo-{$i}.jpg",
                'categories'     => ['General'],
            ], [
                'sender_email'    => 'press@agency-rock.example',
                'security_status' => 'passed',
            ]);
        }

        // Noticia promocional duplicada equivalente a Vader Titular #5 -> debe excluirse de principal y carrusel
        $this->createPostWithMeta([
            'title'          => 'Vader Titular #5!',
            'slug'           => 'vader-titular-5-dup-promo',
            'published_at'   => now()->subMinutes(5),
            'author_email'   => 'promo@dup.example',
            'source_subject' => 'Dup Vader #5',
            'categories'     => ['General'],
        ], [
            'sender_email'    => 'promo@dup.example',
            'security_status' => 'passed',
        ]);

        $response = $this->get('/');
        $response->assertOk();

        $mainPosts = $response->viewData('posts');
        $carouselPosts = $response->viewData('carouselPosts');
        $vaderIds = $response->viewData('noticiasRock')->pluck('id')->all();

        $this->assertCount(3, $mainPosts);
        $this->assertCount(12, $carouselPosts);

        // Las 3 principales son #18, #17, #16
        $this->assertSame([
            'Lanzamiento Rock Promo #18',
            'Lanzamiento Rock Promo #17',
            'Lanzamiento Rock Promo #16',
        ], array_column($mainPosts, 'title'));

        // Las 12 del carrusel son exactamente #15 .. #04 (de más reciente a más antigua)
        $expectedCarousel = [];
        for ($i = 15; $i >= 4; $i--) {
            $expectedCarousel[] = sprintf('Lanzamiento Rock Promo #%02d', $i);
        }
        $this->assertSame($expectedCarousel, array_column($carouselPosts, 'title'));

        // Cero solapamientos entre bloque Vader, 3 principales y 12 del carrusel
        $allIds = array_merge($vaderIds, array_column($mainPosts, 'id'), array_column($carouselPosts, 'id'));
        $this->assertCount(20, array_unique($allIds));

        $html = $response->getContent();
        $this->assertStringContainsString('id="latest-news-carousel"', $html);
        $this->assertStringContainsString('id="latest-news-carousel-track"', $html);
        $this->assertStringContainsString('aria-roledescription="carrusel"', $html);
        $carouselChunk = \Illuminate\Support\Str::between($html, 'id="latest-news-carousel"', '</section>');
        $this->assertNotSame('', $carouselChunk);
        $this->assertStringNotContainsString('setInterval', $carouselChunk);
        $this->assertStringNotContainsString('autoplay', $carouselChunk);
        $this->assertStringContainsString('sevenrock-card-motion', $carouselChunk);
        $this->assertStringContainsString('sevenrock-card-motion-frame', $carouselChunk);
        $this->assertStringContainsString('sevenrock-card-motion-reveal', $carouselChunk);
        $this->assertStringContainsString('sevenrock-card-motion-media', $carouselChunk);
        $this->assertStringContainsString('latest-news-carousel-card--has-reveal', $carouselChunk);
        $this->assertSame(
            1,
            substr_count($carouselChunk, 'Resumen breve promocional exclusivo #15 del lanzamiento de rock.')
        );

        // Comprobar apertura real del primer y último enlace del carrusel
        $this->get($carouselPosts[0]['url'])->assertOk();
        $this->get($carouselPosts[11]['url'])->assertOk();

        // Con pocas noticias (ej. 5 válidas -> 3 principales + 2 en carrusel) muestra únicamente las disponibles
        Post::query()->whereIn('id', collect($promoPosts)->slice(0, 13)->pluck('id'))->delete();
        Cache::flush();

        $fewResponse = $this->get('/');
        $fewResponse->assertOk();
        $this->assertCount(3, $fewResponse->viewData('posts'));
        $this->assertCount(2, $fewResponse->viewData('carouselPosts'));
        $this->assertSame([
            'Lanzamiento Rock Promo #15',
            'Lanzamiento Rock Promo #14',
        ], array_column($fewResponse->viewData('carouselPosts'), 'title'));
    }
}

