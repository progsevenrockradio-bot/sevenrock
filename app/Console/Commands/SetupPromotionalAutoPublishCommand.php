<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\EmailSenderSource;
use App\Models\ThemeSetting;
use App\Services\EditorialTelegramDigestService;
use Illuminate\Console\Command;

/**
 * Prepara o aplica la autorización inicial de agencias y sellos musicales con
 * direcciones originales exactas (sin autorizar dominios completos ni plataformas
 * intermediarias) y deja lista la activación del resumen editorial en Telegram.
 */
class SetupPromotionalAutoPublishCommand extends Command
{
    protected $signature = 'editorial:setup-promotional-autopublish
                            {--apply : Aplica los cambios en base de datos (por defecto solo simula en dry-run)}
                            {--enable-telegram : Activa editorial_telegram_alerts_enabled en el bot/chat existentes}
                            {--only=* : Limita la autorización a slugs concretos del catálogo}';

    protected $description = 'Registra agencias/sellos musicales aprobados por dirección exacta y prepara alertas Telegram sin exponer credenciales.';

    /**
     * Catálogo inicial de agencias y sellos con direcciones originales verificadas.
     * verified_domains se mantiene intencionadamente vacío para NO autorizar dominios completos.
     *
     * @return array<int, array{slug: string, name: string, organization_type: string, authorized_emails: array<int, string>, notes: string}>
     */
    public static function candidateCatalog(): array
    {
        return [
            [
                'slug'              => 'metal-na-lata',
                'name'              => 'Metal Na Lata Press',
                'organization_type' => 'agency',
                'authorized_emails' => ['jzpress4@metalnalata.com.br'],
                'notes'             => 'Agencia de prensa metal verificada (7 publicaciones previas con imagen). Dirección exacta sin dominio abierto.',
            ],
            [
                'slug'              => 'sodeh-records',
                'name'              => 'SODEH Records / PR',
                'organization_type' => 'label',
                'authorized_emails' => ['press@sodeh.ca'],
                'notes'             => 'Sello/PR rock y metal verificado (5 publicaciones previas con imagen). Dirección exacta.',
            ],
            [
                'slug'              => 'metal-devastation-radio',
                'name'              => 'Metal Devastation Radio PR',
                'organization_type' => 'promoter',
                'authorized_emails' => ['zach@metaldevastationradio.com'],
                'notes'             => 'Promotora/radio metal verificada (5 publicaciones previas con imagen). Dirección exacta.',
            ],
            [
                'slug'              => 'recargado-ptt',
                'name'              => 'Recargado PTT Chile',
                'organization_type' => 'agency',
                'authorized_emails' => ['gonzalo@recargadoptt.cl'],
                'notes'             => 'Agencia de prensa rock/metal Chile (5 publicaciones previas). Dirección exacta.',
            ],
            [
                'slug'              => 'inverse-music-group',
                'name'              => 'Inverse Music Group / Records',
                'organization_type' => 'label',
                'authorized_emails' => ['info@inverse.fi'],
                'notes'             => 'Sello finlandés rock/metal verificado (4 publicaciones previas con imagen). Dirección exacta.',
            ],
            [
                'slug'              => 'plugmetal',
                'name'              => 'PlugMetal Press',
                'organization_type' => 'agency',
                'authorized_emails' => ['contacto@plugmetal.com', 'contato@plugmetal.com', 'asesoria@plugmetal.com'],
                'notes'             => 'Agencia y asesoría de medios PlugMetal Magazine (direcciones exactas combinadas sin duplicar organización).',
            ],
            [
                'slug'              => 'impulso-rock',
                'name'              => 'Impulso Rock',
                'organization_type' => 'agency',
                'authorized_emails' => ['promo@newsletter.impulsorock.com'],
                'notes'             => 'Prensa rock España (2 publicaciones previas con imagen). Dirección exacta.',
            ],
            [
                'slug'              => 'reaction-management',
                'name'              => 'Reaction Management',
                'organization_type' => 'agency',
                'authorized_emails' => ['radio@reaction-management.com', 'jay.burnett@reaction-management.com'],
                'notes'             => 'Management y promoción radiofónica (conserva radio@ y combina jay.burnett@). Direcciones exactas.',
            ],
            [
                'slug'              => 'vvision-agency',
                'name'              => 'VVision Agency',
                'organization_type' => 'agency',
                'authorized_emails' => ['contact@vvisionagency.com'],
                'notes'             => 'Agencia musical verificada (publicación previa con imagen). Dirección exacta.',
            ],
            [
                'slug'              => 'grand-sounds-pr',
                'name'              => 'Grand Sounds Promotion',
                'organization_type' => 'agency',
                'authorized_emails' => ['promo@grandsounds.net'],
                'notes'             => 'Agencia PR metal con dirección original propia (excluye intermediario mailchimpapp.com).',
            ],
            [
                'slug'              => 'm4d-music',
                'name'              => 'M4D Music',
                'organization_type' => 'label',
                'authorized_emails' => ['m4d@m4dmusic.com'],
                'notes'             => 'Sello/promotora musical (publicación previa con imagen). Dirección exacta.',
            ],
            [
                'slug'              => 'dazy-records',
                'name'              => 'Dazy Records',
                'organization_type' => 'label',
                'authorized_emails' => ['joe@dazyrecords.com'],
                'notes'             => 'Sello rock Joe Lowe — Dazy Records. Dirección exacta.',
            ],
            [
                'slug'              => 'tarja-virmakari-pr',
                'name'              => 'Tarja Virmakari PR',
                'organization_type' => 'agency',
                'authorized_emails' => ['tarjaalphaomega@gmail.com'],
                'notes'             => 'Agencia/PR Tarja Virmakari. Dirección exacta (nunca dominio gmail.com).',
            ],
            [
                'slug'              => 'purple-sage-pr',
                'name'              => 'Purple Sage PR',
                'organization_type' => 'agency',
                'authorized_emails' => ['purplesagepr@67511877.mailchimpapp.com'],
                'notes'             => 'Purple Sage PR. Dirección exacta (nunca dominio mailchimpapp.com).',
            ],
            [
                'slug'              => 'the-fish-factory',
                'name'              => 'Prensa The Fish Factory',
                'organization_type' => 'label',
                'authorized_emails' => ['prensa@thefishfactory.es'],
                'notes'             => 'Sello/prensa The Fish Factory. Dirección exacta.',
            ],
            [
                'slug'              => 'reyes-del-rock',
                'name'              => 'Reyes del Rock',
                'organization_type' => 'promoter',
                'authorized_emails' => ['raulreyeslml@gmail.com'],
                'notes'             => 'Contacto editorial Reyes del Rock. Dirección exacta (nunca dominio gmail.com).',
            ],
            [
                'slug'              => 'mxeffort',
                'name'              => 'MxEffort',
                'organization_type' => 'agency',
                'authorized_emails' => ['maxeffortpro@11615428.brevosend.com'],
                'notes'             => 'Promotora MxEffort. Dirección exacta (nunca dominio brevosend.com).',
            ],
            [
                'slug'              => 'kostas-salomidis',
                'name'              => 'Kostas Salomidis',
                'organization_type' => 'promoter',
                'authorized_emails' => ['kostassalomidis@yahoo.gr'],
                'notes'             => 'Contacto PR Kostas Salomidis. Dirección exacta (nunca dominio yahoo.gr).',
            ],
            [
                'slug'              => 'emma-scott-pluggin-baby',
                'name'              => 'Emma Scott',
                'organization_type' => 'agency',
                'authorized_emails' => ['plugginbaby@haulix.com'],
                'notes'             => 'Emma Scott — Pluggin Baby. Dirección exacta (nunca dominio haulix.com).',
            ],
            [
                'slug'              => 'veronica-periodista-editorial',
                'name'              => 'Verónica',
                'organization_type' => 'promoter',
                'authorized_emails' => ['periodistaeditorial@gmail.com'],
                'notes'             => 'Contacto editorial Verónica. Dirección exacta (nunca dominio gmail.com).',
            ],
        ];
    }

    public function handle(EditorialTelegramDigestService $telegramService): int
    {
        $apply = (bool) $this->option('apply');
        $enableTelegram = (bool) $this->option('enable-telegram');
        $onlySlugs = array_values(array_filter(array_map('trim', (array) $this->option('only'))));

        $catalog = self::candidateCatalog();
        if ($onlySlugs !== []) {
            $catalog = array_values(array_filter(
                $catalog,
                static fn (array $item): bool => in_array($item['slug'], $onlySlugs, true)
            ));
        }

        $modeLabel = $apply ? 'APLICANDO CAMBIOS' : 'SIMULACIÓN (dry-run, sin escribir en BD)';
        $this->info("== Configuración de Publicación Automática Promocional [{$modeLabel}] ==");

        foreach ($catalog as $entry) {
            if ($apply) {
                $existing = EmailSenderSource::query()->where('slug', $entry['slug'])->first();
                $mergedEmails = array_values(array_unique(array_filter(array_map(
                    static fn ($mail): string => strtolower(trim((string) $mail)),
                    array_merge($existing?->authorized_emails ?? [], $entry['authorized_emails'])
                ))));
                $emailsList = implode(', ', $mergedEmails);

                EmailSenderSource::updateOrCreate(
                    ['slug' => $entry['slug']],
                    [
                        'name'                 => $entry['name'],
                        'organization_type'    => $entry['organization_type'],
                        'authorized_emails'    => $mergedEmails,
                        'verified_domains'     => [], // Nunca autorizar dominios completos automáticamente
                        'status'               => 'authorized',
                        'auto_publish_allowed' => true,
                        'authorized_at'        => $existing?->authorized_at ?? now(),
                        'notes'                => $entry['notes'],
                    ]
                );
                $this->line("  [OK] {$entry['name']} ({$entry['slug']}) -> {$emailsList}");
            } else {
                $emailsList = implode(', ', $entry['authorized_emails']);
                $this->line("  [DRY-RUN] {$entry['name']} ({$entry['slug']}) -> {$emailsList} (verified_domains=[])");
            }
        }

        $theme = ThemeSetting::current();
        $tokenConfigured = $telegramService->resolveBotToken() !== '';
        $chatConfigured = $telegramService->resolveChatId() !== '';

        if ($enableTelegram) {
            if ($apply) {
                $telegramService->setEnabled(true);
                $this->info('  [OK] editorial_telegram_alerts_enabled activado (sin enviar mensajes de prueba).');
            } else {
                $this->line('  [DRY-RUN] Se activaría editorial_telegram_alerts_enabled=true.');
            }
        }

        $this->newLine();
        $this->info('Estado efectivo de interruptores (sin credenciales):');
        $this->line('  - email_processing_enabled: ' . ($theme->email_processing_enabled ? 'true' : 'false'));
        $this->line('  - email_auto_publish: ' . ($theme->email_auto_publish ? 'true' : 'false'));
        $this->line('  - editorial_telegram_alerts_enabled: ' . ($telegramService->isEnabled() ? 'true' : 'false'));
        $this->line('  - telegram_bot_token configurado: ' . ($tokenConfigured ? 'sí' : 'NO'));
        $this->line('  - telegram_chat_id configurado: ' . ($chatConfigured ? 'sí (destino editorial existente)' : 'NO'));

        return self::SUCCESS;
    }
}

