<?php

namespace Tests\Feature\Billing;

use App\Contracts\Services\SettingServiceInterface;
use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Core\Enum\BillingNotificationType;
use App\Core\Enum\DiscountDuration;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentStatus;
use App\Data\Billing\BillingNoticeData;
use App\Models\League;
use App\Models\Setting;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\BillingGraceStartedNotification;
use App\Notifications\BillingTournamentBlockedNotification;
use App\Notifications\BillingUpcomingNotification;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Hoy es 2026-10-26. Próximo cobro en 3 días: torneos que inician un día 29. Suspendidos hoy: inician el 11 de octubre.
 */
class BillingNotificationTest extends TestCase
{
    use InteractsWithBilling, RefreshDatabase;

    private const UPCOMING = '2026-09-29';

    private const TODAY = '2026-10-26';

    private const BLOCKED_TODAY = '2026-10-11';

    private League $league;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['first_name' => 'Laura']);
        $this->league = League::factory()->create(['admin_user_id' => $this->admin->id, 'name' => 'Liga Norte']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function tournament(string $start, array $attributes = [], ?League $league = null): Tournament
    {
        $tournament = $this->billedTournament($start, $attributes, $league ?? $this->league);
        // El periodo 1 de un torneo que ya va en el 2 no debe interferir: se da por pagado.
        $tournament->billingPeriods()->where('starts_on', '<', self::BLOCKED_TODAY)->update(['payment_status' => PaymentStatus::PAID]);

        return $tournament;
    }

    private function runNotify(int $sent, int $skipped = 0, int $failed = 0): void
    {
        $command = $this->artisan('billing:notify')
            ->expectsOutput("billing:notify: {$sent} avisos enviados, {$skipped} omitidos, {$failed} con error.");

        $failed === 0 ? $command->assertSuccessful()->run() : $command->assertFailed()->run();
    }

    /**
     * @param  BillingUpcomingNotification|BillingGraceStartedNotification|BillingTournamentBlockedNotification  $notification
     */
    private function body(object $notification): string
    {
        $mail = $notification->toMail($this->admin);

        return implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines]);
    }

    public function test_upcoming_is_sent_exactly_the_configured_days_before(): void
    {
        Notification::fake();
        $this->tournament(self::UPCOMING, ['discount_name' => 'Lanzamiento', 'discount_percentage' => 25, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT])
            ->update(['name' => 'Copa Otoño']);

        foreach (['2026-10-25 15:00:00', '2026-10-27 15:00:00'] as $day) {
            $this->travelTo($day);
            $this->runNotify(0);
        }

        $this->travelTo('2026-10-26 15:00:00');
        $this->runNotify(1);

        Notification::assertSentToTimes($this->admin, BillingUpcomingNotification::class, 1);
        Notification::assertSentTo($this->admin, BillingUpcomingNotification::class, function (BillingUpcomingNotification $notification) {
            $body = $this->body($notification);
            $this->assertStringContainsString('Próximo cobro de Copa Otoño', $body);
            $this->assertStringContainsString('¡Hola, Laura!', $body);
            $this->assertStringContainsString('Liga Norte', $body);
            $this->assertStringContainsString('- Copa Otoño, del 29 de octubre al 28 de noviembre: $299.25 (precio de lista $399.00; descuento: Lanzamiento, -$99.75)', $body);
            $this->assertStringContainsString('Se cobra por mes iniciado.', $body);

            return true;
        });
        $this->assertDatabaseHas('billing_notifications', ['league_id' => $this->league->id, 'period_number' => 2, 'type' => 'upcoming', 'sent_at' => '2026-10-26 15:00:00']);
    }

    public function test_upcoming_is_not_sent_without_a_charge_or_for_a_finished_tournament(): void
    {
        Notification::fake();
        $this->tournament(self::UPCOMING, ['discount_name' => 'Beca', 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT]);
        $this->tournament(self::UPCOMING, ['status' => TournamentStatus::FINISHED, 'finished_at' => '2026-10-20 12:00:00']);
        $this->tournament(self::UPCOMING, ['plan_name' => null]);

        $this->runNotify(0);

        Notification::assertNothingSent();
    }

    public function test_upcoming_covers_playoffs_and_a_tournament_that_has_not_started(): void
    {
        Notification::fake();
        $this->tournament(self::UPCOMING, ['status' => TournamentStatus::PLAYOFFS]);
        $this->tournament('2026-10-29');

        $this->runNotify(1);

        Notification::assertSentTo($this->admin, BillingUpcomingNotification::class, fn (BillingUpcomingNotification $notification) => array_map(fn (BillingNoticeData $notice) => $notice->period->number, $notification->notices) === [2, 1]);
    }

    public function test_the_reminder_days_come_from_settings_with_three_by_default(): void
    {
        Notification::fake();
        $settings = app(SettingServiceInterface::class);
        $this->assertSame(3, $settings->billingReminderDays());

        Setting::query()->where('key', 'billing_reminder_days')->firstOrFail()->update(['value' => 5]);
        $this->tournament(self::UPCOMING);
        $this->runNotify(0);
        $this->travelTo('2026-10-24 15:00:00');
        $this->runNotify(1);

        Setting::query()->delete();
        $this->assertSame(3, $settings->billingReminderDays());
    }

    public function test_grace_started_is_sent_on_the_first_day_with_the_deadline(): void
    {
        Notification::fake();
        $tournament = $this->tournament(self::TODAY);

        $this->runNotify(1);

        Notification::assertSentTo($this->admin, BillingGraceStartedNotification::class, function (BillingGraceStartedNotification $notification) use ($tournament) {
            $blockedFrom = app(TournamentBillingAccessServiceInterface::class)->blockedFrom($this->periodOf($tournament)->starts_on, 14);
            $this->assertEquals($blockedFrom, $notification->notices[0]->blockedFrom);
            $this->assertSame('2026-11-10', $blockedFrom->toDateString());
            $this->assertStringContainsString('del 26 de octubre al 25 de noviembre: $399.00. Puedes pagarlo hasta el 9 de noviembre; si sigue pendiente, el torneo se suspende el 10 de noviembre.', $this->body($notification));

            return true;
        });

        $this->travelTo('2026-10-27 15:00:00');
        $this->runNotify(0);
    }

    public function test_grace_started_does_not_promise_a_deadline_to_an_already_suspended_tournament(): void
    {
        Notification::fake();
        $this->billedTournament('2026-09-26', [], $this->league);

        $this->runNotify(1);

        Notification::assertSentTo($this->admin, BillingGraceStartedNotification::class, function (BillingGraceStartedNotification $notification) {
            $this->assertStringContainsString('ya está suspendido por un periodo anterior sin pagar', $this->body($notification));
            $this->assertStringNotContainsString('Puedes pagarlo hasta', $this->body($notification));

            return true;
        });
    }

    #[DataProvider('settledStatuses')]
    public function test_settled_periods_are_not_notified(PaymentStatus $status): void
    {
        Notification::fake();

        foreach ([self::TODAY, self::BLOCKED_TODAY] as $start) {
            $this->periodOf($this->tournament($start))->forceFill(['payment_status' => $status])->save();
        }

        $this->runNotify(0);

        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{PaymentStatus}>
     */
    public static function settledStatuses(): array
    {
        return ['pagado' => [PaymentStatus::PAID], 'sin cobro' => [PaymentStatus::NO_CHARGE]];
    }

    public function test_blocked_is_sent_the_day_the_tournament_is_suspended(): void
    {
        Notification::fake();
        $tournament = $this->tournament(self::BLOCKED_TODAY);

        $this->travelTo('2026-10-25 15:00:00');
        $this->runNotify(0);
        $this->assertFalse(app(TournamentBillingAccessServiceInterface::class)->forTournament($tournament)->isSuspended());

        $this->travelTo('2026-10-26 15:00:00');
        $this->runNotify(1);
        $this->assertTrue(app(TournamentBillingAccessServiceInterface::class)->forTournament($tournament)->isSuspended());

        Notification::assertSentTo($this->admin, BillingTournamentBlockedNotification::class, function (BillingTournamentBlockedNotification $notification) use ($tournament) {
            $this->assertSame('2026-10-26', $notification->notices[0]->blockedFrom?->toDateString());
            $body = $this->body($notification);
            $this->assertStringContainsString("{$tournament->name} está suspendido por falta de pago", $body);
            $this->assertStringContainsString('Puedes seguir viéndolo en el panel, pero no operarlo', $body);
            $this->assertStringContainsString('contacta a Velto: contacto@veltosports.com', $body);

            return true;
        });

        $this->travelTo('2026-10-27 15:00:00');
        $this->runNotify(0);
    }

    #[DataProvider('contacts')]
    public function test_both_mails_show_whatsapp_with_a_phone_and_the_mail_address_without_one(?string $saved, ?string $written): void
    {
        Notification::fake();
        Setting::query()->where('key', 'billing_contact')->firstOrFail()->update(['value' => $saved]);
        $this->tournament(self::TODAY)->update(['name' => 'Copa & Otoño']);
        $this->tournament(self::BLOCKED_TODAY)->update(['name' => 'Copa & Otoño']);

        $this->runNotify(2);

        foreach ([
            BillingGraceStartedNotification::class => ['Para pagar o resolver dudas', 'tiene pagos pendientes y se bloqueará el 10 de noviembre. Quiero regularizarlos.'],
            BillingTournamentBlockedNotification::class => ['Para reactivarlo', 'está suspendido por pagos pendientes y quiero reactivarlo.'],
        ] as $class => [$intro, $request]) {
            $mail = Notification::sent($this->admin, $class)->first()->toMail($this->admin);
            $html = (string) $mail->render();

            if ($written !== null) {
                $this->assertNull($mail->actionUrl);
                $this->assertSame("{$intro}, contacta a Velto: {$written}", end($mail->introLines));
                $this->assertStringNotContainsString('wa.me', $html);

                continue;
            }

            $this->assertSame("{$intro}, contacta a Velto:", end($mail->introLines));
            $this->assertSame('Contactar por WhatsApp', $mail->actionText);
            $this->assertSame("https://wa.me/525550000000?text=Hola, soy administrador de la liga Norte. El torneo «Copa & Otoño» {$request}", rawurldecode((string) $mail->actionUrl));
            $this->assertStringNotContainsString('&', (string) $mail->actionUrl);
            $this->assertStringContainsString('>https://wa.me/525550000000</a>', $html);
            $this->assertStringNotContainsString('contacto@veltosports.com', $html);
        }
    }

    /**
     * @return array<string, array{string|null, string|null}> Lo guardado y lo que se escribe; null si va el botón.
     */
    public static function contacts(): array
    {
        return [
            'sin valor' => [null, 'contacto@veltosports.com'],
            'vacío' => ['', 'contacto@veltosports.com'],
            'espacios' => ['  ', 'contacto@veltosports.com'],
            'otro correo' => ['pagos@velto.test', 'pagos@velto.test'],
            'teléfono de 10 dígitos' => ['5550000000', null],
            'teléfono con lada y formato' => ['+52 (555) 000-0000', null],
        ];
    }

    public function test_the_whatsapp_message_covers_several_tournaments(): void
    {
        Notification::fake();
        Setting::query()->where('key', 'billing_contact')->firstOrFail()->update(['value' => '5550000000']);

        foreach (['A', 'B', 'C'] as $name) {
            $this->tournament(self::BLOCKED_TODAY)->update(['name' => $name]);
            $this->tournament(self::TODAY);
        }

        $this->runNotify(2);

        $text = fn (string $class) => rawurldecode((string) Notification::sent($this->admin, $class)->first()->toMail($this->admin)->actionUrl);
        $this->assertStringContainsString('Tengo 3 torneos suspendidos por pagos pendientes (A, B y 1 más) y quiero reactivarlos.', $text(BillingTournamentBlockedNotification::class));
        $this->assertStringContainsString('Tengo 3 torneos con pagos pendientes y quiero regularizarlos.', $text(BillingGraceStartedNotification::class));
    }

    public function test_blocked_is_not_repeated_when_an_older_period_already_suspended_it(): void
    {
        Notification::fake();
        // Debe septiembre y octubre: quedó suspendido el 26 de septiembre.
        $this->billedTournament('2026-09-11', [], $this->league);

        $this->runNotify(0);

        Notification::assertNothingSent();
    }

    public function test_a_finished_tournament_with_a_pending_period_is_notified(): void
    {
        Notification::fake();
        $this->tournament(self::BLOCKED_TODAY, ['status' => TournamentStatus::FINISHED, 'finished_at' => '2026-10-20 12:00:00']);

        $this->runNotify(1);

        Notification::assertSentTo($this->admin, BillingTournamentBlockedNotification::class);
    }

    public function test_running_again_does_not_repeat_and_neither_does_undoing_a_payment(): void
    {
        Notification::fake();
        $tournament = $this->tournament(self::TODAY);

        $this->runNotify(1);
        $this->runNotify(0, 1);

        $this->periodOf($tournament)->forceFill(['payment_status' => PaymentStatus::PAID])->save();
        $this->periodOf($tournament)->forceFill(['payment_status' => PaymentStatus::PENDING])->save();
        $this->runNotify(0, 1);

        Notification::assertSentToTimes($this->admin, BillingGraceStartedNotification::class, 1);
        $this->assertDatabaseCount('billing_notifications', 1);
    }

    public function test_a_league_gets_one_mail_per_type_with_all_its_tournaments(): void
    {
        Notification::fake();
        $names = [];

        foreach ([self::UPCOMING, self::TODAY, self::BLOCKED_TODAY] as $start) {
            $names[$start] = [$this->tournament($start)->name, $this->tournament($start)->name];
        }

        $other = League::factory()->create();
        $this->tournament(self::TODAY, [], $other);

        $this->runNotify(4);

        foreach ([
            self::UPCOMING => BillingUpcomingNotification::class,
            self::TODAY => BillingGraceStartedNotification::class,
            self::BLOCKED_TODAY => BillingTournamentBlockedNotification::class,
        ] as $start => $class) {
            Notification::assertSentToTimes($this->admin, $class, 1);
            Notification::assertSentTo($this->admin, $class, function (object $notification) use ($names, $start) {
                foreach ($names[$start] as $name) {
                    $this->assertStringContainsString("- {$name}, del ", $this->body($notification));
                }

                return true;
            });
        }

        Notification::assertSentToTimes($other->admin, BillingGraceStartedNotification::class, 1);
        $this->assertDatabaseCount('billing_notifications', 7);
    }

    public function test_a_tournament_added_later_the_same_day_is_notified_alone(): void
    {
        Notification::fake();
        $this->tournament(self::TODAY);
        $this->runNotify(1);
        $late = $this->tournament(self::TODAY);

        $this->runNotify(1);

        $sent = Notification::sent($this->admin, BillingGraceStartedNotification::class);
        $this->assertCount(2, $sent);
        $this->assertSame([$late->id], array_map(fn (BillingNoticeData $notice) => $notice->tournament->id, $sent->last()->notices));
    }

    public function test_leagues_without_a_reachable_admin_are_skipped_without_error(): void
    {
        Notification::fake();
        $this->tournament(self::TODAY);
        $this->tournament(self::UPCOMING);
        $this->admin->delete();
        $deleted = League::factory()->create();
        $this->tournament(self::BLOCKED_TODAY, [], $deleted);
        $deleted->delete();
        $withoutEmail = League::factory()->create(['admin_user_id' => User::factory()->create(['email' => ''])->id]);
        $this->tournament(self::TODAY, [], $withoutEmail);

        $this->runNotify(0, 4);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('billing_notifications', 0);
    }

    public function test_a_failed_mail_does_not_stop_the_others_and_is_retried_on_the_next_run(): void
    {
        $other = League::factory()->create();
        $this->tournament(self::TODAY);
        $this->tournament(self::TODAY, [], $other);
        $delivered = [];
        $broken = true;
        // Con el correo real (mailer `array`): se rompe justo al enviar a la primera liga.
        EventFacade::listen(NotificationSending::class, function (NotificationSending $event) use (&$delivered, &$broken): void {
            if ($broken && $event->notifiable->is($this->admin)) {
                throw new RuntimeException('SMTP caído');
            }

            $delivered[] = $event->notifiable->id;
        });

        $this->runNotify(1, 0, 1);
        $this->assertSame([$other->admin_user_id], $delivered);
        $this->assertDatabaseMissing('billing_notifications', ['league_id' => $this->league->id]);

        $broken = false;
        $this->runNotify(1, 1);
        $this->runNotify(0, 2);

        $this->assertSame([$other->admin_user_id, $this->admin->id], $delivered);
    }

    public function test_an_interrupted_delivery_is_not_retried(): void
    {
        Notification::fake();
        $tournament = $this->tournament(self::TODAY);
        $this->runNotify(1);
        $tournament->getConnection()->table('billing_notifications')->update(['sent_at' => null]);

        $this->runNotify(0, 1);

        Notification::assertSentToTimes($this->admin, BillingGraceStartedNotification::class, 1);
    }

    public function test_dry_run_lists_without_sending_or_saving(): void
    {
        Notification::fake();
        $first = $this->tournament(self::TODAY);
        $second = $this->tournament(self::TODAY);

        $this->artisan('billing:notify --dry-run')
            ->expectsOutput("grace_started: Liga Norte ({$first->name}, {$second->name})")
            ->expectsOutput('billing:notify (simulación): 1 avisos por enviar, 0 omitidos, 0 con error.')
            ->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertDatabaseCount('billing_notifications', 0);

        $this->runNotify(1);
        $this->artisan('billing:notify --dry-run')
            ->expectsOutput('billing:notify (simulación): 0 avisos por enviar, 1 omitidos, 0 con error.')
            ->assertSuccessful();
    }

    public function test_each_type_can_be_turned_off_from_settings(): void
    {
        Notification::fake();
        $setting = Setting::query()->where('key', 'billing_notification_types')->firstOrFail();
        $this->assertSame(['upcoming', 'grace_started', 'blocked'], $setting->value);

        foreach ([self::UPCOMING, self::TODAY, self::BLOCKED_TODAY] as $start) {
            $this->tournament($start);
        }

        $setting->update(['value' => []]);
        $this->runNotify(0);

        $setting->update(['value' => ['upcoming', 'blocked']]);
        $this->runNotify(2);
        Notification::assertNotSentTo($this->admin, BillingGraceStartedNotification::class);

        $setting->delete();
        $this->assertSame(BillingNotificationType::cases(), app(SettingServiceInterface::class)->billingNotificationTypes());
    }

    public function test_the_mails_render_without_internal_data(): void
    {
        foreach ([self::UPCOMING, self::TODAY, self::BLOCKED_TODAY] as $start) {
            $this->tournament($start)->billingPeriods()->update(['adjustment_reason' => 'Motivo interno', 'payment_note' => 'Nota interna']);
        }

        $html = [];
        EventFacade::listen(NotificationSending::class, function (NotificationSending $event) use (&$html): void {
            $html[] = (string) $event->notification->toMail($event->notifiable)->render();
        });

        $this->runNotify(3);

        $this->assertCount(3, $html);

        foreach ($html as $mail) {
            $this->assertStringContainsString('Laura', $mail);
            $this->assertStringNotContainsString('Motivo interno', $mail);
            $this->assertStringNotContainsString('Nota interna', $mail);
        }
    }

    public function test_the_command_is_scheduled_after_billing_generate_with_retries_the_same_day(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event) => str_contains((string) $event->command, 'billing:notify')
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 9,12,17 * * *', $events[0]->expression);
        $this->assertSame('America/Mexico_City', $events[0]->timezone);
        $this->assertTrue($events[0]->withoutOverlapping);
    }
}
