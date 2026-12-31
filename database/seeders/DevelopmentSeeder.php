<?php

namespace Database\Seeders;

use App\Contracts\Repositories\LeaguePlanRepositoryInterface;
use App\Contracts\Repositories\ScheduleRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Contracts\Services\BillingAdjustmentServiceInterface;
use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Contracts\Services\MatchServiceInterface;
use App\Contracts\Services\PlayoffScheduleServiceInterface;
use App\Contracts\Services\PlayoffServiceInterface;
use App\Contracts\Services\RegistrationChangeServiceInterface;
use App\Contracts\Services\ScheduleGeneratorServiceInterface;
use App\Core\Enum\DiscountDuration;
use App\Core\Enum\FieldStatus;
use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\LeagueStatus;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\PaymentMethod;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\PlayerGender;
use App\Core\Enum\RegistrationStatus;
use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TeamStatus;
use App\Core\Enum\TournamentGender;
use App\Core\Enum\TournamentGroupType;
use App\Core\Enum\TournamentStatus;
use App\Models\Discount;
use App\Models\Field;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\LeagueReferee;
use App\Models\Plan;
use App\Models\Player;
use App\Models\PlayerLeagueBan;
use App\Models\PlayoffSource;
use App\Models\PlayoffTie;
use App\Models\Registration;
use App\Models\Roster;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentGroup;
use App\Models\User;
use App\Services\PlayerEligibility;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DevelopmentSeeder extends Seeder
{
    private const INACTIVE_LEAGUE = 'Liga Inactiva';

    /** Ligas de facturación; el índice distingue a su administrador. */
    private const BILLING_LEAGUES = [1 => 'Liga Facturación', 2 => 'Liga Facturación Norte', 3 => 'Liga Facturación Sur'];

    /** Descuento y torneo para ver el descuento en los próximos cobros. */
    private const ACCESS_LEAGUES = ['Liga Cobranza', 'Liga Cobranza Finalizada'];

    private const WHOLE_DISCOUNT = 'Descuento 20% todo el torneo';

    private const WHOLE_DISCOUNT_TOURNAMENT = 'Torneo con 20% todo el torneo';

    private const REFEREES = 10;

    private const REFEREES_PER_LEAGUE = 3;

    private const FIELDS_PER_LEAGUE = 3;

    private const MANAGERS = 15;

    private const DEMO_LEAGUE_PREFIX = 'Liga Demo ';

    private const PLAYERS = 100;

    /** Jugadores activos de cada equipo inscrito, de 12 a 15 según el equipo. */
    private const MIN_SQUAD = 12;

    private const MAX_SQUAD = 15;

    /**
     * Solicitudes y bajas de cada inscripción de las ligas base, además de su plantilla activa.
     *
     * @var array<string, int>
     */
    private const OTHER_ROWS_PLAN = ['pending' => 2, 'rejected' => 2, 'cancelled' => 2, 'removed' => 1];

    /** Primer dorsal de esas filas, para no chocar con los de la plantilla activa. */
    private const OTHER_ROWS_JERSEY = 60;

    /** Inscritos por torneo: los primeros de TEAM_NAMES; el resto queda libre para probar la inscripción. */
    private const TEAMS_PER_TOURNAMENT = 10;

    /**
     * Ventanas semanales (día ISO, inicio, fin) que se aplican a todas las canchas de la liga demo. Cada torneo de una
     * misma liga usa un patrón distinto (días distintos), así no chocan entre sí.
     *
     * @var list<list<array{0: int, 1: string, 2: string}>>
     */
    private const WINDOW_PATTERNS = [
        [[6, '08:00', '14:00'], [7, '08:00', '12:00']],
        [[5, '17:00', '22:00'], [3, '17:00', '22:00']],
        [[2, '17:00', '22:00'], [4, '17:00', '22:00']],
    ];

    /**
     * Ligas demo: canchas, equipos propios y escenarios de torneo (el índice es el patrón de ventanas).
     *
     * @var array<int, array{fields: int, teams: int, tournaments: list<string>}>
     */
    private const DEMO_LEAGUES = [
        1 => ['fields' => 3, 'teams' => 8, 'tournaments' => ['regular', 'playoffs', 'groups']],
        2 => ['fields' => 2, 'teams' => 16, 'tournaments' => ['four_groups', 'to_close', 'tied']],
        3 => ['fields' => 4, 'teams' => 8, 'tournaments' => ['finished', 'two_playoffs', 'withdrawal']],
        4 => ['fields' => 3, 'teams' => 25, 'tournaments' => ['t25_planning', 't25_to_close']],
        5 => ['fields' => 2, 'teams' => 25, 'tournaments' => ['t25_tied', 'minimums']],
        6 => ['fields' => 3, 'teams' => 16, 'tournaments' => ['tied_ten', 'tied_groups']],
        7 => ['fields' => 3, 'teams' => 16, 'tournaments' => ['finished_one', 'finished_two', 'finished_groups', 'finished_none']],
        // Un solo lugar en sus planes (ver seedLeaguePlans).
        8 => ['fields' => 2, 'teams' => 10, 'tournaments' => ['regular', 'groups']],
    ];

    private const SINGLE_PLACE_DEMO_LEAGUE = 8;

    /** Equipos por liga. */
    private const TEAM_NAMES = [
        'Halcones', 'Tigres', 'Águilas', 'Leones', 'Toros',
        'Lobos', 'Pumas', 'Panteras', 'Rayos', 'Cometas',
        'Dragones', 'Cóndores', 'Jaguares', 'Titanes',
    ];

    /**
     * Datos de prueba para trabajar en local. Nunca se ejecuta en producción
     * (ver DatabaseSeeder). Seguro de correr varias veces: el admin usa updateOrCreate
     * y el resto solo se crea si todavía no existe (ligas, usuarios por rol).
     */
    public function run(): void
    {
        $this->seedSuperAdmin();
        $this->call(PlansSeeder::class);
        $this->seedDiscounts();

        $leagues = $this->seedLeagues();
        $this->seedTournaments($leagues);
        $this->seedReferees($leagues);

        $this->seedUsersWithRole(RoleEnum::MANAGER, self::MANAGERS, 'DT');
        $this->seedTeams($leagues);
        $this->seedOddTournament($leagues);
        $this->seedUsersWithRole(RoleEnum::PLAYER, self::PLAYERS, 'JUG');
        $this->seedPlayers();
        $this->seedRosters($leagues);
        $this->seedPlayerScenarios($leagues);
        $this->seedSchedulingScenarios($leagues);
        $this->seedRoleTestUsers($leagues);
        $this->seedDemoLeagues();
        $this->seedInactiveLeague();
        $this->seedMobileRosterTestData($leagues);
        $this->seedSquads();
        $this->seedOtherRosterRows($leagues);
        $this->seedRefereeTestMatches($leagues);
        $this->seedLeaguePlans();
        $this->seedBillingScenarios();
        $this->seedBillingAccessScenarios();
        app(BillingPeriodSyncServiceInterface::class)->syncAll();
        $this->settleOtherLeagues();
    }

    /**
     * Fuera de las ligas de cobranza nadie debe nada: así ningún otro torneo queda en gracia ni suspendido.
     */
    private function settleOtherLeagues(): void
    {
        Tournament::query()
            ->whereHas('league', fn ($league) => $league->whereNotIn('name', self::ACCESS_LEAGUES))
            ->whereHas('billingPeriods', fn ($periods) => $periods->where('payment_status', PaymentStatus::PENDING))
            ->get()
            ->each(fn (Tournament $tournament) => $this->markPeriodsAsPaid($tournament, null));
    }

    /**
     * Descuentos de ejemplo, solo para desarrollo: en producción los crea el superadministrador desde el panel.
     */
    private function seedDiscounts(): void
    {
        $discounts = [
            ['Primer torneo 50%', 50, DiscountDuration::MONTHS, 1],
            ['Primer torneo 20%', 20, DiscountDuration::WHOLE_TOURNAMENT, null],
            ['Piloto gratis', 100, DiscountDuration::WHOLE_TOURNAMENT, null],
            ['Dos meses 25%', 25, DiscountDuration::MONTHS, 2],
            [self::WHOLE_DISCOUNT, 20, DiscountDuration::WHOLE_TOURNAMENT, null],
        ];

        foreach ($discounts as [$name, $percentage, $type, $months]) {
            Discount::query()->firstOrCreate(
                ['name' => $name],
                ['percentage' => $percentage, 'duration_type' => $type, 'duration_months' => $months]
            );
        }
    }

    /**
     * Planes asignados para poder activar torneos: a cada liga sin ninguno, «Hasta 32 equipos» con varios lugares y
     * «Hasta 8 equipos» con uno (para probar el tope). La liga demo de un solo lugar recibe uno ya ocupado por su
     * torneo en curso, así que activar el de planeación se rechaza. Los demás torneos en curso quedan sin plan, como
     * los anteriores a esta función.
     */
    private function seedLeaguePlans(): void
    {
        $plans = Plan::query()->get()->keyBy('name');
        $createdBy = User::query()->where('email', 'admin@example.com')->value('id');

        foreach (League::query()->orderBy('id')->get() as $league) {
            if ($league->leaguePlans()->exists()) {
                continue;
            }

            $single = $league->name === self::DEMO_LEAGUE_PREFIX.self::SINGLE_PLACE_DEMO_LEAGUE;
            $assignments = $single ? ['Hasta 16 equipos' => 1] : ['Hasta 32 equipos' => 5, 'Hasta 8 equipos' => 1];

            foreach ($assignments as $name => $quantity) {
                $plan = $plans->get($name);

                if ($plan === null) {
                    continue;
                }

                $leaguePlan = new LeaguePlan;
                $leaguePlan->forceFill([
                    'league_id' => $league->id,
                    'plan_id' => $plan->id,
                    'quantity' => $quantity,
                    'plan_name' => $plan->name,
                    'max_teams' => $plan->max_teams,
                    'monthly_price' => $plan->monthly_price,
                    'created_by' => $createdBy,
                ])->save();

                $running = $single ? $league->tournaments()->where('status', TournamentStatus::IN_PROGRESS)->first() : null;

                if ($running !== null) {
                    app(TournamentRepositoryInterface::class)->activateWithPlan($running, $leaguePlan);
                }
            }
        }
    }

    /**
     * Torneos con historial de facturación, con fechas relativas a hoy. Cada uno se crea una sola vez (por nombre en su
     * liga) y se activa como lo haría el API; después se generan sus periodos y se marcan los pagados.
     */
    private function seedBillingScenarios(): void
    {
        [$centro, $norte, $sur] = $this->seedBillingLeagues();
        $today = CarbonImmutable::today();
        $ago = fn (int $months): CarbonImmutable => $today->subMonthsNoOverflow($months);
        // El día 31 más reciente de hace al menos tres meses.
        $month = $today->startOfMonth()->subMonthsNoOverflow(3);

        while ($month->daysInMonth !== 31) {
            $month = $month->subMonthNoOverflow();
        }

        $recent = $today->subDays(3)->max($today->startOfMonth());

        // [liga, nombre, inicio, descuento, periodos que quedan pagados (null = todos)]
        $scenarios = [
            [$centro, 'Apertura - 5 meses, todo pagado', $ago(5), null, null],
            [$centro, 'Torneo finalizado', $ago(6), null, null],
            [$norte, 'Torneo con descuento primer mes', $ago(4), 'Primer torneo 50%', 3],
            [$norte, 'Torneo descuento 2 meses', $ago(3), 'Dos meses 25%', 2],
            [$norte, 'Torneo recién iniciado', $recent, null, 0],
            [$sur, 'Torneo piloto gratis', $ago(3), 'Piloto gratis', 0],
            [$sur, 'Torneo inicio día 31', $month->setDay(31), null, 2],
            [$sur, 'Torneo con inicio futuro', $today->addDays(10), null, 0],
        ];

        foreach ($scenarios as [$league, $name, $start, $discountName]) {
            if (Tournament::query()->where('league_id', $league->id)->where('name', $name)->exists()) {
                continue;
            }

            $this->seedActivatedTournament($league, $name, $start, $discountName);
        }

        Tournament::query()
            ->where('league_id', $centro->id)
            ->where('name', 'Torneo finalizado')
            ->where('status', TournamentStatus::IN_PROGRESS)
            ->first()
            ?->forceFill(['status' => TournamentStatus::FINISHED, 'finished_at' => $ago(1)])
            ->save();

        $this->seedWholeDiscountTournament($centro, $today->subDays(40));

        app(BillingPeriodSyncServiceInterface::class)->syncAll();

        foreach ($scenarios as [$league, $name, , , $paid]) {
            $this->markPeriodsAsPaid(Tournament::query()->where('league_id', $league->id)->where('name', $name)->firstOrFail(), $paid);
        }

        $this->seedPeriodAdjustments();
    }

    /**
     * Ligas para probar la gracia y la suspensión; son las únicas con adeudos.
     *
     * Las fechas son relativas al día en que se siembra y no se mueven al volver a ejecutar el seeder: con los días el
     * torneo en gracia pasa a suspendido. Para refrescarlas hay que volver a sembrar la base de desarrollo desde cero
     * (`php artisan migrate:fresh` y `php artisan db:seed --class=DevelopmentSeeder`; borra todos los datos).
     */
    private function seedBillingAccessScenarios(): void
    {
        $today = CarbonImmutable::today();
        $current = $this->seedBillingAccessLeague('LIGACOB1', 'liga.cobranza@example.com', self::ACCESS_LEAGUES[0]);
        $finished = $this->seedBillingAccessLeague('LIGACOB2', 'liga.cobranza2@example.com', self::ACCESS_LEAGUES[1]);

        // [liga, nombre, días desde el inicio, pagado]
        $scenarios = [
            [$current, 'Torneo en gracia', 5, false],
            [$current, 'Torneo suspendido', 20, false],
            [$current, 'Torneo al corriente', 10, true],
            [$finished, 'Torneo finalizado con adeudo', 45, false],
            [$finished, 'Torneo finalizado al corriente', 10, true],
        ];

        foreach ($scenarios as [$league, $name, $days, $paid]) {
            if (Tournament::query()->where('league_id', $league->id)->where('name', $name)->exists()) {
                continue;
            }

            $this->seedActivatedTournament($league, $name, $today->subDays($days), null);
            $tournament = Tournament::query()->where('league_id', $league->id)->where('name', $name)->firstOrFail();

            if ($name === 'Torneo finalizado con adeudo') {
                $tournament->forceFill(['status' => TournamentStatus::FINISHED, 'finished_at' => $today->subDays(10)])->save();
            }

            app(BillingPeriodSyncServiceInterface::class)->syncTournament($tournament);

            if ($paid) {
                $this->markPeriodsAsPaid($tournament, null);
            }
        }

        // Para comprobar que la deuda del finalizado no deja activarlo.
        if (! Tournament::query()->where('league_id', $finished->id)->where('name', 'Torneo por activar')->exists()) {
            Tournament::factory()->create(['league_id' => $finished->id, 'name' => 'Torneo por activar', 'start_date' => $today->addDays(15)->toDateString()]);
        }
    }

    private function seedBillingAccessLeague(string $code, string $email, string $name): League
    {
        $league = League::query()->where('name', $name)->first();

        if ($league !== null) {
            return $league;
        }

        $admin = User::query()->where('email', $email)->first()
            ?? User::factory()->create(['user_code' => $code, 'phone' => $this->phone(), 'email' => $email]);
        $admin->roles()->sync([RoleEnum::LEAGUE_ADMIN->value]);

        return League::factory()->create(['admin_user_id' => $admin->id, 'name' => $name]);
    }

    private function seedPeriodAdjustments(): void
    {
        $actor = User::query()->where('email', 'admin@example.com')->first();

        if ($actor === null) {
            return;
        }

        // El último periodo pendiente de cada torneo: uno al 50% y otro al 100%, que queda sin cobro.
        foreach ([
            ['Torneo descuento 2 meses', 50, 'Acuerdo comercial con la liga por el retraso en el arranque'],
            ['Torneo inicio día 31', 100, 'Cortesía por la promoción de apertura'],
        ] as [$name, $percentage, $reason]) {
            $tournament = Tournament::query()->where('name', $name)->first();

            if ($tournament === null || $tournament->billingPeriods()->whereNotNull('adjusted_at')->exists()) {
                continue;
            }

            $period = $tournament->billingPeriods()->where('payment_status', PaymentStatus::PENDING)->orderByDesc('number')->first();

            if ($period !== null) {
                app(BillingAdjustmentServiceInterface::class)->adjust($period, $percentage, $reason, $actor);
            }
        }
    }

    /**
     * @return list<League>
     */
    private function seedBillingLeagues(): array
    {
        $leagues = [];

        foreach (self::BILLING_LEAGUES as $number => $name) {
            $league = League::query()->where('name', $name)->first();

            if ($league === null) {
                $email = $number === 1 ? 'liga.facturacion@example.com' : "liga.facturacion{$number}@example.com";
                $admin = User::query()->where('email', $email)->first()
                    ?? User::factory()->create(['user_code' => "LIGAFAC{$number}", 'phone' => $this->phone(), 'email' => $email]);
                $admin->roles()->sync([RoleEnum::LEAGUE_ADMIN->value]);
                $league = League::factory()->create(['admin_user_id' => $admin->id, 'name' => $name]);
            }

            $leagues[] = $league;
        }

        return $leagues;
    }

    /**
     * Activa con el plan de la liga que corresponde al descuento, consumiendo un uso como en la activación real.
     */
    private function seedActivatedTournament(League $league, string $name, CarbonImmutable $start, ?string $discountName): void
    {
        $leaguePlan = $this->seedBillingLeaguePlan($league, $discountName);
        $tournament = Tournament::factory()->create(['league_id' => $league->id, 'name' => $name, 'start_date' => $start->toDateString()]);

        app(TournamentRepositoryInterface::class)->activateWithPlan(
            $tournament,
            $leaguePlan,
            app(LeaguePlanRepositoryInterface::class)->consumeDiscount($leaguePlan)
        );
    }

    /**
     * Torneo en curso con 20% durante todo el torneo, con su propio plan asignado de un solo lugar.
     */
    private function seedWholeDiscountTournament(League $league, CarbonImmutable $start): void
    {
        if (Tournament::query()->where('league_id', $league->id)->where('name', self::WHOLE_DISCOUNT_TOURNAMENT)->exists()) {
            return;
        }

        $plan = Plan::query()->where('name', 'Hasta 16 equipos')->firstOrFail();
        $discount = Discount::query()->where('name', self::WHOLE_DISCOUNT)->firstOrFail();
        $leaguePlans = app(LeaguePlanRepositoryInterface::class);

        $leaguePlan = new LeaguePlan;
        $leaguePlan->forceFill([
            'league_id' => $league->id,
            'plan_id' => $plan->id,
            'quantity' => 1,
            'plan_name' => $plan->name,
            'max_teams' => $plan->max_teams,
            'monthly_price' => $plan->monthly_price,
            'created_by' => User::query()->where('email', 'admin@example.com')->value('id'),
        ])->save();
        $leaguePlan = $leaguePlans->applyDiscount($leaguePlan, $discount);

        $tournament = Tournament::factory()->create([
            'league_id' => $league->id,
            'name' => self::WHOLE_DISCOUNT_TOURNAMENT,
            'start_date' => $start->toDateString(),
        ]);
        app(TournamentRepositoryInterface::class)->activateWithPlan($tournament, $leaguePlan, $leaguePlans->consumeDiscount($leaguePlan));
        app(BillingPeriodSyncServiceInterface::class)->syncTournament($tournament);
    }

    /**
     * Un plan por liga y descuento, con lugares para los torneos de ejemplo y uno libre.
     */
    private function seedBillingLeaguePlan(League $league, ?string $discountName): LeaguePlan
    {
        $plan = Plan::query()->where('name', 'Hasta 16 equipos')->firstOrFail();
        $discount = $discountName === null ? null : Discount::query()->where('name', $discountName)->firstOrFail();
        $existing = LeaguePlan::query()->where('league_id', $league->id)->where('plan_id', $plan->id)->where('discount_id', $discount?->id)->first();

        if ($existing !== null) {
            // Si se agrega un torneo a un plan ya lleno, se amplía.
            if ($existing->occupied() >= $existing->quantity) {
                $existing->forceFill(['quantity' => $existing->quantity + 1])->save();
            }

            return $existing;
        }

        $leaguePlan = new LeaguePlan;
        $leaguePlan->forceFill([
            'league_id' => $league->id,
            'plan_id' => $plan->id,
            'quantity' => $discount === null ? 4 : 2,
            'plan_name' => $plan->name,
            'max_teams' => $plan->max_teams,
            'monthly_price' => $plan->monthly_price,
            'created_by' => User::query()->where('email', 'admin@example.com')->value('id'),
        ])->save();

        return $discount === null ? $leaguePlan : app(LeaguePlanRepositoryInterface::class)->applyDiscount($leaguePlan, $discount);
    }

    /**
     * Marca como pagados los primeros `$upTo` periodos (null = todos). Los de importe cero se quedan sin cobro.
     * También completa los ya pagados que no tengan método, de corridas anteriores.
     */
    private function markPeriodsAsPaid(Tournament $tournament, ?int $upTo): void
    {
        $adminId = User::query()->where('email', 'admin@example.com')->value('id');
        $periods = $tournament->billingPeriods()
            ->where('amount', '>', 0)
            ->when($upTo !== null, fn ($query) => $query->where('number', '<=', $upTo))
            ->where(fn ($query) => $query
                ->where('payment_status', PaymentStatus::PENDING)
                ->orWhere(fn ($paid) => $paid->where('payment_status', PaymentStatus::PAID)->whereNull('payment_method')))
            ->get();
        $examples = [
            [PaymentMethod::CASH, 'Pago en efectivo en la oficina'],
            [PaymentMethod::TRANSFER, 'Transferencia, referencia 004512'],
            [PaymentMethod::OTHER, 'Compensado con un saldo a favor'],
        ];

        foreach ($periods as $period) {
            [$method, $note] = $examples[($period->number - 1) % count($examples)];

            $period->forceFill([
                'payment_status' => PaymentStatus::PAID,
                'paid_on' => $period->starts_on->toDateString(),
                'payment_method' => $method,
                'payment_note' => $note,
                'paid_at' => $period->starts_on->setTime(10, 0),
                'paid_by' => $adminId,
            ])->save();
        }
    }

    /**
     * Teléfono de 10 dígitos numéricos, único porque la columna tiene índice único.
     */
    private function phone(): string
    {
        return fake()->unique()->numerify('##########');
    }

    private function seedSuperAdmin(): void
    {
        $admin = User::query()->updateOrCreate(
            ['email' => 'admin@example.com'],
            ['first_name' => 'Admin', 'last_name' => 'Demo', 'user_code' => 'ADMIN001', 'phone' => '5500000000', 'password' => 'password', 'photo_url' => 'https://placehold.co/400x400?text=AD']
        );
        $admin->forceFill(['email_verified_at' => now()])->save();
        $admin->roles()->sync([RoleEnum::SUPERADMIN->value]);
    }

    /**
     * 2 encargados: el primero con 2 ligas y el segundo con 3.
     *
     * @return list<League>
     */
    private function seedLeagues(): array
    {
        // Las ligas demo, la inactiva y las de facturación son aparte: no cuentan como ligas base.
        $base = League::query()
            ->where('name', 'not like', self::DEMO_LEAGUE_PREFIX.'%')
            ->whereNotIn('name', [self::INACTIVE_LEAGUE, ...array_values(self::BILLING_LEAGUES), ...self::ACCESS_LEAGUES])
            ->with('admin')
            ->orderBy('id');

        if ($base->exists()) {
            return $base->get()->all();
        }

        $admins = User::factory(2)
            ->sequence(
                ['user_code' => 'LIGA001', 'phone' => $this->phone()],
                ['user_code' => 'LIGA002', 'phone' => $this->phone()],
            )
            ->create();

        foreach ($admins as $admin) {
            $admin->roles()->sync([RoleEnum::LEAGUE_ADMIN->value]);
        }

        $leagues = [];

        foreach ([0, 0, 1, 1, 1] as $adminIndex) {
            $leagues[] = League::factory()->create(['admin_user_id' => $admins[$adminIndex]->id]);
        }

        return $leagues;
    }

    /**
     * @param  list<League>  $leagues
     */
    private function seedTournaments(array $leagues): void
    {
        $startDate = now()->addMonth()->toDateString();

        foreach ($leagues as $league) {
            if ($league->tournaments()->exists()) {
                continue;
            }

            // Apertura a una vuelta y Clausura a dos; la duración es de 60 min salvo en el Clausura de la primera liga.
            foreach (['Torneo Apertura', 'Torneo Clausura'] as $index => $name) {
                Tournament::factory()->create([
                    'league_id' => $league->id,
                    'name' => $name,
                    'start_date' => $startDate,
                    'rounds' => $index + 1,
                    'match_duration_minutes' => $league->is($leagues[0]) && $index === 1 ? 50 : 60,
                ]);
            }

            // Las canchas son de la liga, no del torneo: 3 activas por liga.
            for ($number = 1; $number <= self::FIELDS_PER_LEAGUE; $number++) {
                Field::factory()->create(['league_id' => $league->id, 'name' => "Cancha {$number}"]);
            }
        }
    }

    /**
     * 10 árbitros repartidos en las ligas, 3 por liga (se reutilizan en círculo).
     *
     * @param  list<League>  $leagues
     */
    private function seedReferees(array $leagues): void
    {
        if (LeagueReferee::query()->exists()) {
            return;
        }

        $referees = User::factory(self::REFEREES)
            ->sequence(fn ($sequence) => ['user_code' => sprintf('ARB%03d', $sequence->index + 1), 'phone' => $this->phone()])
            ->create();

        foreach ($referees as $referee) {
            $referee->roles()->sync([RoleEnum::REFEREE->value]);
        }

        foreach ($leagues as $leagueIndex => $league) {
            for ($i = 0; $i < self::REFEREES_PER_LEAGUE; $i++) {
                $referee = $referees[($leagueIndex * self::REFEREES_PER_LEAGUE + $i) % self::REFEREES];

                LeagueReferee::factory()->create([
                    'league_id' => $league->id,
                    'user_id' => $referee->id,
                ]);
            }
        }
    }

    /**
     * 14 equipos por liga, con los delegados existentes repartidos en círculo; los 10 primeros se inscriben en
     * cada torneo de la liga y los otros 4 quedan disponibles. Un delegado puede llevar equipos de varias ligas.
     * Solo crea los equipos que faltan por nombre, así que completa una base ya sembrada.
     *
     * @param  list<League>  $leagues
     */
    private function seedTeams(array $leagues): void
    {
        $managerIds = User::query()
            ->whereHas('roles', fn ($q) => $q->where('roles.id', RoleEnum::MANAGER->value))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $next = 0;

        foreach ($leagues as $league) {
            $existing = $league->teams()->pluck('name')->all();

            foreach (array_diff(self::TEAM_NAMES, $existing) as $name) {
                Team::factory()->create([
                    'league_id' => $league->id,
                    'name' => $name,
                    'manager_user_id' => $managerIds === [] ? null : $managerIds[$next++ % count($managerIds)],
                ]);
            }

            $teams = $league->teams()->whereIn('name', array_slice(self::TEAM_NAMES, 0, self::TEAMS_PER_TOURNAMENT))->get();

            foreach ($league->tournaments()->get() as $tournament) {
                if ($tournament->registrations()->exists()) {
                    continue;
                }

                foreach ($teams as $team) {
                    Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id]);
                }
            }
        }
    }

    /**
     * @param  list<array{0: TournamentGroup, 1: int, 2: int}>  $sources  grupo de origen, posición inicial y final
     * @param  list<int>|null  $roundLegs
     */
    private function seedPlayoff(Tournament $tournament, string $name, array $sources, ?array $roundLegs): TournamentGroup
    {
        $playoff = new TournamentGroup;
        $playoff->forceFill([
            'tournament_id' => $tournament->id,
            'name' => $name,
            'type' => TournamentGroupType::PLAYOFF,
            'start_date' => null,
            'round_interval_days' => 7,
            'round_dates' => null,
            'round_legs' => $roundLegs,
        ])->save();

        foreach ($sources as [$group, $from, $to]) {
            $source = new PlayoffSource;
            $source->forceFill(['playoff_group_id' => $playoff->id, 'source_group_id' => $group->id, 'position_start' => $from, 'position_end' => $to])->save();
        }

        return $playoff;
    }

    /**
     * Semifinal 1 (1 vs 4): ida 0-3 a favor del mejor sembrado, vuelta 0-3 para el otro (global 3-3) y penales 4-5.
     * Semifinal 2 (2 vs 3): ida 1-1 y vuelta pendiente.
     */
    private function seedSemifinalResults(Tournament $tournament, TournamentGroup $playoff): void
    {
        $matches = app(MatchServiceInterface::class);
        $tie = fn (int $position) => PlayoffTie::query()->where('group_id', $playoff->id)->where('round_index', 1)->where('bracket_position', $position)->firstOrFail();

        [$leg1, $leg2] = $tie(1)->matches->all();
        $matches->recordResult($tournament, $leg1, 0, 3);
        $matches->recordResult($tournament, $leg2, 0, 3, 4, 5);

        $matches->recordResult($tournament, $tie(2)->matches->firstOrFail(), 1, 1);
    }

    /**
     * «Torneo Impar» en curso, doble vuelta, de la primera liga: Grupo A con 5 equipos y Grupo B con 4, sin partidos
     * ni liguillas (al generar: A = 10 jornadas y 20 partidos, B = 6 jornadas y 12, total 32). No hace nada si ya existe.
     *
     * @param  list<League>  $leagues
     */
    private function seedOddTournament(array $leagues): void
    {
        $league = $leagues[0] ?? null;

        if ($league === null || $league->tournaments()->where('name', 'Torneo Impar')->exists()) {
            return;
        }

        $tournament = Tournament::factory()->status(TournamentStatus::IN_PROGRESS)->create([
            'league_id' => $league->id,
            'name' => 'Torneo Impar',
            'gender' => TournamentGender::MIXED,
            'min_age' => null,
            'max_age' => null,
            'rounds' => 2,
            'min_matches_for_playoffs' => null,
            'start_date' => now()->subWeek()->toDateString(),
        ]);

        $tournament->groups()->where('name', TournamentGroup::DEFAULT_NAME)->delete();
        $teams = $league->teams()->where('status', TeamStatus::ACTIVE)->orderBy('id')->take(9)->get();

        foreach ([['Grupo A', 0, 5], ['Grupo B', 5, 4]] as [$name, $offset, $size]) {
            $group = new TournamentGroup;
            $group->forceFill(['tournament_id' => $tournament->id, 'name' => $name, 'type' => TournamentGroupType::REGULAR_STAGE])->save();

            foreach ($teams->slice($offset, $size) as $team) {
                Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id, 'group_id' => $group->id]);
            }
        }

        // Calendario de emparejamientos sin horarios generados: el flujo completo se prueba desde el generador.
        app(MatchServiceInterface::class)->generate($tournament, false);
        $this->seedScheduleConfig($tournament, $league);
    }

    /**
     * Horarios de «Torneo Impar» (60 min) desde el próximo lunes: sábado 8:00-14:00 en las canchas 1 y 2 (la 2 partida en
     * 8:00-9:00 y 10:00-14:00), domingo 8:00-12:00 en las canchas 1, 2 y 3, y un bloqueo de todo el día en la quinta
     * semana. Usa las canchas activas de la liga por orden (Cancha 1, 2 y 3).
     */
    private function seedScheduleConfig(Tournament $tournament, League $league): void
    {
        $fields = $league->fields()->where('status', FieldStatus::ACTIVE)->orderBy('id')->take(3)->get();
        $monday = now()->next(CarbonInterface::MONDAY)->startOfDay()->toImmutable();
        $saturday = 6;
        $sunday = 7;
        $windows = [];

        foreach ($fields as $index => $field) {
            if ($index < 2) {
                $saturdayRanges = $index === 1 ? [['08:00', '09:00'], ['10:00', '14:00']] : [['08:00', '14:00']];

                foreach ($saturdayRanges as [$start, $end]) {
                    $windows[] = ['weekday' => $saturday, 'field_id' => $field->id, 'start_time' => $start, 'end_time' => $end];
                }
            }

            $windows[] = ['weekday' => $sunday, 'field_id' => $field->id, 'start_time' => '08:00', 'end_time' => '12:00'];
        }

        $blocks = [[
            'date' => $monday->addWeeks(4)->addDays($saturday - 1)->toDateString(),
            'field_id' => null,
            'start_time' => null,
            'end_time' => null,
            'reason' => 'Día festivo',
        ]];

        app(ScheduleRepositoryInterface::class)->replace($tournament, $monday->toDateString(), $windows, $blocks);

        // Un partido ya fijado (sábado de la primera semana, 8:00 en la Cancha 1) para probar que el generador no lo mueve.
        $first = $fields->first();
        $locked = $tournament->matches()->where('matchday', 1)->orderBy('id')->first();

        if ($first !== null && $locked !== null) {
            $locked->forceFill([
                'match_datetime' => $monday->addDays($saturday - 1)->setTime(8, 0)->toDateTimeString(),
                'field_id' => $first->id,
                'schedule_locked' => true,
            ])->save();
        }
    }

    /**
     * Escenarios para probar la edición manual de horarios y el árbitro en la primera liga: 4 árbitros activos más
     * (uno de ellos juega en «Torneo Impar»), 1 inactivo, y «Torneo Cruzado», un segundo torneo en curso con los mismos
     * equipos y partidos ya programados y fijados en las canchas 1 y 2 de la primera semana, para probar conflictos
     * entre torneos. No hace nada si ya existen.
     *
     * @param  list<League>  $leagues
     */
    private function seedSchedulingScenarios(array $leagues): void
    {
        $league = $leagues[0] ?? null;

        if ($league === null || User::query()->where('user_code', 'ARB101')->exists()) {
            return;
        }

        $referees = User::factory(5)
            ->sequence(fn ($sequence) => ['user_code' => sprintf('ARB%03d', 101 + $sequence->index), 'phone' => $this->phone()])
            ->create();

        foreach ($referees as $index => $referee) {
            $roles = $index === 4 ? [RoleEnum::REFEREE->value, RoleEnum::PLAYER->value] : [RoleEnum::REFEREE->value];
            $referee->roles()->sync($roles);

            $link = LeagueReferee::factory();
            $link = $index === 3 ? $link->inactive() : $link;
            $link->create(['league_id' => $league->id, 'user_id' => $referee->id]);
        }

        $this->seedRefereePlayer($league, $referees[4]);
        $this->seedCrossTournament($league);
    }

    /**
     * El árbitro también juega en el primer equipo de «Torneo Impar» (plantilla activa con el dorsal 99).
     */
    private function seedRefereePlayer(League $league, User $referee): void
    {
        $registration = $league->tournaments()->where('name', 'Torneo Impar')->first()?->registrations()->orderBy('id')->first();

        if ($registration === null) {
            return;
        }

        $player = Player::factory()->gender(PlayerGender::MALE)->create(['user_id' => $referee->id]);
        $row = new Roster;
        $row->forceFill([
            'registration_id' => $registration->id,
            'team_id' => $registration->team_id,
            'tournament_id' => $registration->tournament_id,
            'player_id' => $player->id,
            'jersey_number' => 99,
            'status' => RosterStatus::ACTIVE,
            'requested_by_user_id' => $league->admin_user_id,
            'requested_at' => now()->subDays(10),
            'responded_at' => now()->subDays(9),
        ])->save();
    }

    /**
     * Juega todos los partidos de liguilla, ronda por ronda: gana el equipo de inscripción más antigua (en la vuelta
     * también, así que el global lo decide ese equipo sin penales).
     */
    private function playAllPlayoffMatches(Tournament $tournament): void
    {
        $matches = app(MatchServiceInterface::class);
        $strength = $tournament->registrations()->orderBy('id')->pluck('id')->flip();

        for ($pass = 0; $pass < 10; $pass++) {
            $pending = GameMatch::query()
                ->where('tournament_id', $tournament->id)
                ->where('status', '!=', MatchStatus::PLAYED)
                ->whereNotNull('home_registration_id')
                ->whereNotNull('away_registration_id')
                ->orderBy('id')
                ->get();

            if ($pending->isEmpty()) {
                return;
            }

            foreach ($pending as $match) {
                $homeWins = $strength[$match->home_registration_id] < $strength[$match->away_registration_id];
                $matches->recordResult($tournament, $match, $homeWins ? 2 : 0, $homeWins ? 0 : 2);
            }
        }
    }

    /**
     * Datos para probar en la app las solicitudes de plantilla, con la contraseña «password»: el delegado
     * delegado.prueba@example.com dirige «Halcones Prueba», inscrito en «Torneo Prueba App» (en planeación, mixto,
     * sin límite de edad, 12 jugadores de un máximo de 15). Dos jugadores libres para invitar por clave: PRUEBA01 (varonil) y
     * PRUEBA02 (femenil). No hace nada si ya existen.
     *
     * @param  list<League>  $leagues
     */
    private function seedMobileRosterTestData(array $leagues): void
    {
        $league = $leagues[0] ?? null;

        if ($league === null || User::query()->where('email', 'delegado.prueba@example.com')->exists()) {
            return;
        }

        $manager = User::factory()->create([
            'email' => 'delegado.prueba@example.com', 'first_name' => 'Delegado', 'last_name' => 'Prueba',
            'user_code' => 'DELPRUEB', 'phone' => $this->phone(),
        ]);
        $manager->roles()->sync([RoleEnum::MANAGER->value]);

        $team = Team::factory()->create(['league_id' => $league->id, 'manager_user_id' => $manager->id, 'name' => 'Halcones Prueba']);
        $tournament = Tournament::factory()->status(TournamentStatus::PLANNING)->create([
            'league_id' => $league->id,
            'name' => 'Torneo Prueba App',
            'gender' => TournamentGender::MIXED,
            'max_roster_size' => 15,
            'start_date' => now()->addMonth()->toDateString(),
        ]);
        Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id]);

        foreach ([['PRUEBA01', 'Pedro', PlayerGender::MALE], ['PRUEBA02', 'Paula', PlayerGender::FEMALE]] as [$code, $name, $gender]) {
            $user = User::factory()->create([
                'email' => strtolower($code).'@example.com', 'first_name' => $name, 'last_name' => 'Prueba',
                'user_code' => $code, 'phone' => $this->phone(),
            ]);
            $user->roles()->sync([RoleEnum::PLAYER->value]);
            Player::factory()->gender($gender)->create(['user_id' => $user->id, 'birth_date' => '1998-03-15']);
        }
    }

    /**
     * Usuarios para probar los 403 por rol, con la contraseña «password»: un árbitro activo de la primera liga
     * (arbitro.prueba@example.com) y un jugador con plantilla activa en su primer torneo (jugador.prueba@example.com).
     * No hace nada si ya existen.
     *
     * @param  list<League>  $leagues
     */
    private function seedRoleTestUsers(array $leagues): void
    {
        $league = $leagues[0] ?? null;

        if ($league === null || User::query()->where('email', 'arbitro.prueba@example.com')->exists()) {
            return;
        }

        $referee = User::factory()->create(['email' => 'arbitro.prueba@example.com', 'user_code' => 'ARBPRUEBA', 'phone' => $this->phone()]);
        $referee->roles()->sync([RoleEnum::REFEREE->value]);
        LeagueReferee::factory()->create(['league_id' => $league->id, 'user_id' => $referee->id]);

        $user = User::factory()->create(['email' => 'jugador.prueba@example.com', 'user_code' => 'JUGPRUEBA', 'phone' => $this->phone()]);
        $user->roles()->sync([RoleEnum::PLAYER->value]);

        $registration = $league->tournaments()->where('name', 'Torneo Impar')->first()?->registrations()->orderBy('id')->first();

        if ($registration === null) {
            return;
        }

        $player = Player::factory()->gender(PlayerGender::MALE)->create(['user_id' => $user->id]);
        $row = new Roster;
        $row->forceFill([
            'registration_id' => $registration->id,
            'team_id' => $registration->team_id,
            'tournament_id' => $registration->tournament_id,
            'player_id' => $player->id,
            'jersey_number' => 98,
            'status' => RosterStatus::ACTIVE,
            'requested_by_user_id' => $league->admin_user_id,
            'requested_at' => now()->subDays(10),
            'responded_at' => now()->subDays(9),
        ])->save();
    }

    /**
     * Partidos de «Torneo Impar» para probar el modo árbitro de la app: arbitro.prueba@example.com pita hoy dos (en una
     * hora y en tres, el primero con el equipo de jugador.prueba) y uno mañana, en la primera cancha de la liga. Las
     * horas salen del momento en que se corre el seeder. No hace nada si el árbitro ya tiene partidos.
     *
     * @param  list<League>  $leagues
     */
    private function seedRefereeTestMatches(array $leagues): void
    {
        $league = $leagues[0] ?? null;
        $referee = User::query()->where('email', 'arbitro.prueba@example.com')->first();
        $tournament = $league?->tournaments()->where('name', 'Torneo Impar')->first();

        if ($league === null || $referee === null || $tournament === null
            || GameMatch::query()->where('referee_user_id', $referee->id)->exists()) {
            return;
        }

        $first = (int) $tournament->registrations()->orderBy('id')->value('id');
        $free = fn () => GameMatch::query()->where('tournament_id', $tournament->id)->whereNull('match_datetime')->orderBy('matchday')->orderBy('id');
        $matches = $free()->where(fn ($q) => $q->where('home_registration_id', $first)->orWhere('away_registration_id', $first))->take(1)->get()
            ->concat($free()->where('home_registration_id', '!=', $first)->where('away_registration_id', '!=', $first)->take(2)->get())
            ->values();

        $start = now()->addHour()->startOfHour();
        $times = [$start, $start->copy()->addHours(2), $start->copy()->addDay()];
        $fieldId = $league->fields()->orderBy('id')->value('id');

        foreach ($matches as $index => $match) {
            $match->forceFill(['referee_user_id' => $referee->id, 'match_datetime' => $times[$index], 'field_id' => $fieldId])->save();
        }
    }

    /**
     * «Torneo Cruzado»: en curso, con los 4 primeros equipos activos de la liga (también juegan en «Torneo Impar») y su
     * calendario de emparejamientos; dos partidos fijados el sábado de la primera semana (9:00 y 10:00, Cancha 1) y dos
     * el domingo (8:00 y 9:00, Cancha 2), en las mismas canchas y fechas que los horarios de «Torneo Impar».
     */
    private function seedCrossTournament(League $league): void
    {
        if ($league->tournaments()->where('name', 'Torneo Cruzado')->exists()) {
            return;
        }

        $tournament = Tournament::factory()->status(TournamentStatus::IN_PROGRESS)->create([
            'league_id' => $league->id,
            'name' => 'Torneo Cruzado',
            'gender' => TournamentGender::MIXED,
            'min_age' => null,
            'max_age' => null,
            'start_date' => now()->subWeek()->toDateString(),
        ]);
        $group = $tournament->groups()->firstOrFail();

        foreach ($league->teams()->where('status', TeamStatus::ACTIVE)->orderBy('id')->take(4)->get() as $team) {
            Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id, 'group_id' => $group->id]);
        }

        app(MatchServiceInterface::class)->generate($tournament, false);

        $fields = $league->fields()->where('status', FieldStatus::ACTIVE)->orderBy('id')->take(2)->get();
        $monday = now()->next(CarbonInterface::MONDAY)->startOfDay()->toImmutable();
        $slots = [[5, 9, 0], [5, 10, 0], [6, 8, 1], [6, 9, 1]];

        foreach ($tournament->matches()->orderBy('matchday')->orderBy('id')->take(4)->get()->values() as $index => $match) {
            [$offset, $hour, $fieldIndex] = $slots[$index];
            $field = $fields[$fieldIndex] ?? null;

            if ($field === null) {
                continue;
            }

            $match->forceFill([
                'match_datetime' => $monday->addDays($offset)->setTime($hour, 0)->toDateTimeString(),
                'field_id' => $field->id,
                'schedule_locked' => true,
            ])->save();
        }
    }

    /**
     * Guarda la configuración de horarios de un torneo con las canchas activas de la liga por orden (Cancha 1, 2, 3).
     *
     * @param  list<array{0: int, 1: int, 2: string, 3: string}>  $windows  día de la semana (1 = lunes), índice de cancha, inicio y fin
     */
    private function seedScheduleWindows(Tournament $tournament, League $league, string $startDate, array $windows): void
    {
        $fields = $league->fields()->where('status', FieldStatus::ACTIVE)->orderBy('id')->get();
        $rows = [];

        foreach ($windows as [$weekday, $fieldIndex, $start, $end]) {
            $field = $fields[$fieldIndex] ?? null;

            if ($field !== null) {
                $rows[] = ['weekday' => $weekday, 'field_id' => $field->id, 'start_time' => $start, 'end_time' => $end];
            }
        }

        app(ScheduleRepositoryInterface::class)->replace($tournament, $startDate, $rows, []);
    }

    /**
     * Plantilla activa de cada equipo inscrito en cualquier torneo: de 12 a 15 jugadores que solo juegan en ese equipo.
     * Si el equipo está en varios torneos lleva a los mismos jugadores, con el mismo dorsal. Los que ya estaban activos
     * solo en ese equipo (usuarios de prueba, casos de arriba) cuentan como parte de la plantilla. Una inscripción que ya
     * tiene 12 o más activos no se toca, así que es seguro correrlo varias veces.
     */
    private function seedSquads(): void
    {
        $eligibility = new PlayerEligibility;
        $positions = [];

        $teams = Team::query()
            ->whereHas('registrations', fn ($registration) => $registration->where('status', RegistrationStatus::ACTIVE))
            ->with(['league', 'registrations' => fn ($registration) => $registration->where('status', RegistrationStatus::ACTIVE)->with(['team', 'tournament'])->orderBy('id')])
            ->orderBy('id')
            ->get();

        foreach ($teams as $team) {
            $position = $positions[$team->league_id] = ($positions[$team->league_id] ?? -1) + 1;
            $size = self::MIN_SQUAD + $position % (self::MAX_SQUAD - self::MIN_SQUAD + 1);
            $active = Roster::query()->where('status', RosterStatus::ACTIVE)->whereIn('registration_id', $team->registrations->pluck('id'))->get();
            $incomplete = $team->registrations->filter(fn (Registration $registration) => $active->where('registration_id', $registration->id)->count() < self::MIN_SQUAD);

            if ($incomplete->isEmpty()) {
                continue;
            }

            $tournaments = $team->registrations->pluck('tournament');
            $squad = Player::query()
                ->whereIn('id', $active->pluck('player_id'))
                ->whereDoesntHave('rosters', fn ($roster) => $roster->where('status', RosterStatus::ACTIVE)->where('team_id', '!=', $team->id))
                ->orderBy('id')
                ->get()
                ->filter(fn (Player $player) => $tournaments->every(fn (Tournament $tournament) => $eligibility->isEligible($player, $tournament)))
                ->take($size)
                ->values();
            $squad = $squad->concat($this->createSquadPlayers($size - $squad->count(), $tournaments));
            $jerseys = $active->pluck('jersey_number', 'player_id')->all();
            $rows = [];

            foreach ($incomplete as $registration) {
                $open = Roster::query()->where('registration_id', $registration->id)->whereIn('status', [RosterStatus::ACTIVE, RosterStatus::PENDING])->get();
                $used = $open->pluck('jersey_number')->all();
                $playing = $open->where('status', RosterStatus::ACTIVE)->pluck('player_id')->all();
                $missing = $size - count($playing);

                foreach ($squad->whereNotIn('id', $playing)->take($missing) as $player) {
                    $jersey = $jerseys[$player->id] ?? 1;

                    while (in_array($jersey, $used, true) || (! isset($jerseys[$player->id]) && in_array($jersey, $jerseys, true))) {
                        $jersey++;
                    }

                    $jerseys[$player->id] ??= $jersey;
                    $used[] = $jersey;
                    $rows[] = $this->rosterRow($registration, $player, $jersey, RosterStatus::ACTIVE->value, (int) $team->league->admin_user_id);
                }
            }

            Roster::query()->insert($rows);
        }
    }

    /**
     * Jugadores nuevos (usuario con rol jugador y perfil) para una plantilla. Si el equipo juega en un torneo varonil o
     * femenil todos son de esa rama; si no, se alternan. Inserta en bloque porque son miles en total.
     *
     * @param  Collection<int, Tournament>  $tournaments
     * @return Collection<int, Player>
     */
    private function createSquadPlayers(int $count, Collection $tournaments): Collection
    {
        if ($count <= 0) {
            return collect();
        }

        $genders = array_values(array_filter(
            PlayerGender::cases(),
            fn (PlayerGender $gender) => $tournaments->every(fn (Tournament $tournament) => $tournament->gender->accepts($gender))
        ));

        if ($genders === []) {
            throw new RuntimeException('Un equipo de prueba está inscrito en torneos de ramas distintas.');
        }

        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        $next = (int) User::query()->withTrashed()->max('id');
        $codes = array_map(fn (int $number) => 'JUGE'.($next + $number), range(1, $count));

        User::query()->insert(array_map(
            fn (string $code) => User::factory()->make(['user_code' => $code, 'phone' => $this->phone()])->getAttributes() + $timestamps,
            $codes
        ));
        $userIds = User::query()->whereIn('user_code', $codes)->orderBy('id')->pluck('id');
        DB::table('role_user')->insert($userIds->map(fn (int $id) => ['user_id' => $id, 'role_id' => RoleEnum::PLAYER->value])->all());
        Player::query()->insert($userIds->map(
            fn (int $id, int $index) => Player::factory()->gender($genders[$index % count($genders)])->make(['user_id' => $id])->getAttributes() + $timestamps
        )->all());

        return Player::query()->whereIn('user_id', $userIds)->orderBy('id')->get();
    }

    /**
     * Solicitudes pendientes, rechazadas y canceladas y una baja ({@see self::OTHER_ROWS_PLAN}) en cada inscripción de las
     * ligas base que solo tiene plantilla activa, para probar los demás estados. Son de jugadores que no están en ningún
     * equipo, cumplen rama y edad y no tienen veto vigente. Las pendientes no pasan del máximo de la plantilla.
     *
     * @param  list<League>  $leagues
     */
    private function seedOtherRosterRows(array $leagues): void
    {
        $eligibility = new PlayerEligibility;
        $free = Player::query()
            ->whereHas('user', fn ($user) => $user->where('email', 'not like', '%prueba%'))
            ->whereDoesntHave('rosters', fn ($roster) => $roster->where('status', RosterStatus::ACTIVE))
            ->orderBy('id')
            ->get();

        foreach ($leagues as $league) {
            $banned = PlayerLeagueBan::query()->where('league_id', $league->id)->whereNull('lifted_at')->pluck('player_id')->all();

            foreach ($league->tournaments()->where('name', '!=', 'Torneo Prueba App')->orderBy('id')->get() as $tournament) {
                $registrations = $tournament->registrations()
                    ->where('status', RegistrationStatus::ACTIVE)
                    ->whereDoesntHave('rosters', fn ($roster) => $roster->where('status', '!=', RosterStatus::ACTIVE))
                    ->with('team')
                    ->withCount(['rosters as active_count' => fn ($roster) => $roster->where('status', RosterStatus::ACTIVE)])
                    ->orderBy('id')
                    ->get();
                $taken = Roster::query()->where('tournament_id', $tournament->id)->pluck('player_id')->all();
                $players = $free->whereNotIn('id', [...$banned, ...$taken])
                    ->filter(fn (Player $player) => $eligibility->isEligible($player, $tournament))
                    ->values();
                $rows = [];

                foreach ($registrations as $registration) {
                    $jersey = self::OTHER_ROWS_JERSEY;

                    foreach (self::OTHER_ROWS_PLAN as $status => $count) {
                        if ($status === RosterStatus::PENDING->value && $tournament->max_roster_size !== null) {
                            $count = max(min($count, $tournament->max_roster_size - (int) $registration->getAttribute('active_count')), 0);
                        }

                        for ($i = 0; $i < $count && $players->isNotEmpty(); $i++) {
                            $rows[] = $this->rosterRow($registration, $players->shift(), $jersey++, $status, (int) $league->admin_user_id);
                        }
                    }
                }

                Roster::query()->insert($rows);
            }
        }
    }

    /**
     * Fila de roster de un estado: las pendientes no tienen respuesta y la removida lleva quién, cuándo y por qué.
     *
     * @return array<string, mixed>
     */
    private function rosterRow(Registration $registration, Player $player, int $jersey, string $status, int $adminId): array
    {
        $pending = $status === RosterStatus::PENDING->value;
        $removed = $status === RosterStatus::REMOVED->value;
        $requestedDays = match ($status) {
            RosterStatus::PENDING->value => 2,
            RosterStatus::ACTIVE->value, RosterStatus::REMOVED->value => 20,
            default => 12,
        };

        return [
            'registration_id' => $registration->id,
            'team_id' => $registration->team_id,
            'tournament_id' => $registration->tournament_id,
            'player_id' => $player->id,
            'jersey_number' => $jersey,
            'status' => $status,
            'requested_by_user_id' => $registration->team->manager_user_id ?? $adminId,
            'requested_at' => now()->subDays($requestedDays),
            'responded_at' => $pending ? null : now()->subDays($requestedDays - 1),
            'removed_by_user_id' => $removed ? $adminId : null,
            'removed_at' => $removed ? now()->subDays(3) : null,
            'removal_reason' => $removed ? 'Baja solicitada por el delegado' : null,
            'rejoin_authorized_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function seedUsersWithRole(RoleEnum $role, int $total, string $codePrefix): void
    {
        $existing = User::query()->whereHas('roles', fn ($q) => $q->where('roles.id', $role->value))->count();
        $missing = $total - $existing;

        if ($missing <= 0) {
            return;
        }

        User::factory($missing)
            ->sequence(fn ($sequence) => [
                'user_code' => sprintf('%s%03d', $codePrefix, $existing + $sequence->index + 1),
                'phone' => $this->phone(),
            ])
            ->create()
            ->each(fn (User $user) => $user->roles()->sync([$role->value]));
    }

    /**
     * Perfil de jugador (fecha de nacimiento, rama y QR) para cada usuario con rol jugador que aún no lo tiene;
     * la rama se alterna para tener de ambas.
     */
    private function seedPlayers(): void
    {
        $users = User::query()
            ->whereHas('roles', fn ($q) => $q->where('roles.id', RoleEnum::PLAYER->value))
            ->whereDoesntHave('player')
            ->orderBy('id')
            ->get();

        foreach ($users as $index => $user) {
            Player::factory()
                ->gender($index % 2 === 0 ? PlayerGender::MALE : PlayerGender::FEMALE)
                ->create(['user_id' => $user->id]);
        }
    }

    /**
     * Solicitudes y bajas de la primera liga para probar el panel: el primer equipo del Torneo Apertura (máximo de 15
     * jugadores, queda en 14 de 15) y el del Torneo Clausura tienen filas en todos los estados. También crea el Torneo
     * Relámpago. La plantilla activa la pone {@see self::seedSquads()}. No hace nada si ya hay rosters.
     *
     * @param  list<League>  $leagues
     */
    private function seedRosters(array $leagues): void
    {
        $league = $leagues[0] ?? null;

        if ($league === null || Roster::query()->exists()) {
            return;
        }

        $players = Player::query()->orderBy('id')->get();
        $admin = $league->admin;

        if ($players->isEmpty() || $admin === null) {
            return;
        }

        $cursor = 0;
        $rows = function (Registration $registration, array $plan) use ($players, $admin, &$cursor): void {
            $team = $registration->team;
            $requestedBy = $team->manager_user_id ?? $admin->id;
            $jersey = self::OTHER_ROWS_JERSEY;

            foreach ($plan as $entry) {
                [$status, $count] = $entry;

                for ($i = 0; $i < $count; $i++) {
                    $row = new Roster;
                    $row->forceFill([
                        'registration_id' => $registration->id,
                        'team_id' => $registration->team_id,
                        'tournament_id' => $registration->tournament_id,
                        'player_id' => $players[$cursor++ % $players->count()]->id,
                        'jersey_number' => $jersey++,
                        'status' => $status,
                        'requested_by_user_id' => $requestedBy,
                        'requested_at' => now()->subDays(10),
                        'responded_at' => $status === RosterStatus::PENDING ? null : now()->subDays(9),
                    ]);

                    if ($status === RosterStatus::REMOVED) {
                        $row->forceFill([
                            'removed_by_user_id' => $admin->id,
                            'removed_at' => now()->subDays(2),
                            'removal_reason' => $entry[2] ?? 'Baja solicitada por el delegado',
                            // El segundo removido de la lista ya tiene el reingreso autorizado.
                            'rejoin_authorized_at' => ($entry[3] ?? false) ? now()->subDay() : null,
                        ]);
                    }

                    $row->save();
                }
            }
        };

        $all = [
            [RosterStatus::REJECTED, 1],
            [RosterStatus::CANCELLED, 1],
            [RosterStatus::REMOVED, 1, 'Doble inscripción en otro equipo'],
            [RosterStatus::REMOVED, 1, 'Cambio de ciudad', true],
        ];

        $apertura = $league->tournaments()->where('name', 'Torneo Apertura')->first();

        if ($apertura !== null) {
            $apertura->forceFill(['max_roster_size' => self::MAX_SQUAD])->save();
            $aperturaRegistration = $apertura->registrations()->with('team')->orderBy('id')->first();

            if ($aperturaRegistration !== null) {
                $rows($aperturaRegistration, [[RosterStatus::PENDING, 2], ...$all]);
            }
        }

        $clausura = $league->tournaments()->where('name', 'Torneo Clausura')->first();
        $clausuraRegistration = $clausura?->registrations()->with('team')->orderBy('id')->first();

        if ($clausuraRegistration !== null) {
            $rows($clausuraRegistration, [[RosterStatus::PENDING, 2], ...$all]);
        }

        $this->seedTournamentInProgress($league);
    }

    /**
     * Torneo en curso con dos equipos.
     */
    private function seedTournamentInProgress(League $league): void
    {
        $tournament = Tournament::factory()->create([
            'league_id' => $league->id,
            'name' => 'Torneo Relámpago',
            'start_date' => now()->subWeek()->toDateString(),
            'status' => TournamentStatus::IN_PROGRESS,
        ]);

        $teams = $league->teams()->orderBy('id')->skip(10)->take(2)->get();

        foreach ($teams as $team) {
            Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id]);
        }
    }

    /**
     * Casos para probar el listado de jugadores, la rama y el veto, con los últimos jugadores sembrados (los
     * rosters de arriba usan los primeros): uno vetado y uno con veto levantado en la primera liga; un varón con
     * roster activo en un torneo varonil (bloquea cambiar la rama) y otro con roster solo en torneos mixtos; uno con
     * rosters en dos ligas (activo en una y dado de baja en la otra: nadie juega en dos equipos); edades distintas, algunos sin foto; y varones con solicitud pending (dos en la Copa Varonil y uno
     * en un torneo mixto) para probar que al corregir la rama a femenil las pending del torneo varonil pasan a
     * cancelled y la del mixto se conserva. No hace nada si ya hay vetos.
     *
     * @param  list<League>  $leagues
     */
    private function seedPlayerScenarios(array $leagues): void
    {
        $league = $leagues[0] ?? null;
        $other = $leagues[1] ?? null;

        if ($league === null || $other === null || PlayerLeagueBan::query()->exists()) {
            return;
        }

        $players = Player::query()->with('user')->orderByDesc('id')->take(11)->get()->values();
        $admin = $league->admin;
        $registrations = fn (Tournament $tournament) => $tournament->registrations()->with('team')->orderBy('id')->get();

        if ($players->count() < 11 || $admin === null) {
            return;
        }

        [$banned, $lifted, $maleActive, $mixedOnly, $twoLeagues, $noPhoto, $older, $young, $pendingTigres, $pendingHalcones, $pendingMixed] = $players->all();

        // Edades y fotos distintas.
        foreach ([[$noPhoto, '2001-03-10'], [$older, '1978-08-21'], [$young, now()->subYears(19)->toDateString()]] as [$player, $birth]) {
            $player->forceFill(['birth_date' => $birth])->save();
        }
        $noPhoto->user?->forceFill(['photo_url' => null])->save();
        $older->user?->forceFill(['photo_url' => null])->save();

        foreach ([$banned, $lifted] as $player) {
            $ban = new PlayerLeagueBan;
            $ban->forceFill(['player_id' => $player->id, 'league_id' => $league->id, 'banned_by_user_id' => $admin->id, 'reason' => 'Agresión al árbitro en la jornada 3'])->save();
        }
        PlayerLeagueBan::query()->where('player_id', $lifted->id)->update(['lifted_at' => now()->subDay(), 'lifted_by_user_id' => $admin->id]);

        $maleActive->forceFill(['gender' => PlayerGender::MALE])->save();
        $twoLeagues->forceFill(['gender' => PlayerGender::MALE])->save();

        foreach ([$pendingTigres, $pendingHalcones, $pendingMixed] as $player) {
            $player->forceFill(['gender' => PlayerGender::MALE])->save();
        }

        $varonil = Tournament::factory()->create([
            'league_id' => $league->id,
            'name' => 'Copa Varonil',
            'gender' => TournamentGender::MALE,
            'start_date' => now()->addMonth()->toDateString(),
        ]);
        $teams = $league->teams()->orderBy('id')->take(2)->get();

        foreach ($teams as $team) {
            Registration::factory()->create(['tournament_id' => $varonil->id, 'team_id' => $team->id]);
        }

        $varonilRegistration = $registrations($varonil)->first();
        $leagueTournaments = $league->tournaments()->where('name', 'Torneo Clausura')->first();
        $mixedRegistrations = $leagueTournaments === null ? collect() : $registrations($leagueTournaments);
        $otherTournament = $other->tournaments()->orderBy('id')->first();
        $otherRegistration = $otherTournament === null ? null : $registrations($otherTournament)->first();

        $rows = [
            [$varonilRegistration, $maleActive, 40],
            [$registrations($varonil)->get(1), $pendingTigres, 50, RosterStatus::PENDING],
            [$varonilRegistration, $pendingHalcones, 51, RosterStatus::PENDING],
            [$mixedRegistrations->get(0), $pendingMixed, 52, RosterStatus::PENDING],
            [$mixedRegistrations->get(2), $mixedOnly, 41],
            [$mixedRegistrations->get(1), $twoLeagues, 42],
            [$otherRegistration, $twoLeagues, 43, RosterStatus::REMOVED],
        ];

        foreach ($rows as $entry) {
            [$registration, $player, $jersey] = $entry;
            $status = $entry[3] ?? RosterStatus::ACTIVE;

            if ($registration === null) {
                continue;
            }

            $row = new Roster;
            $row->forceFill([
                'registration_id' => $registration->id,
                'team_id' => $registration->team_id,
                'tournament_id' => $registration->tournament_id,
                'player_id' => $player->id,
                'jersey_number' => $jersey,
                'status' => $status,
                'requested_by_user_id' => $registration->team->manager_user_id ?? $admin->id,
                'requested_at' => now()->subDays(5),
                'responded_at' => $status === RosterStatus::PENDING ? null : now()->subDays(4),
            ]);

            if ($status === RosterStatus::REMOVED) {
                $row->forceFill([
                    'removed_by_user_id' => $other->admin_user_id,
                    'removed_at' => now()->subDays(2),
                    'removal_reason' => 'Se cambió a un equipo de otra liga',
                ]);
            }

            $row->save();
        }
    }

    /**
     * Ligas demo («Liga Demo 1», «Liga Demo 2», …): cada una con su admin, de 2 a 4 canchas, árbitros activos (una cancha
     * más que canchas, para cubrir partidos simultáneos) y equipos propios, y con 2 o 3 de los torneos de ejemplo
     * completos. Nada se comparte con otras ligas, y los torneos de una misma liga usan días de la semana distintos
     * (WINDOW_PATTERNS) para no chocar en canchas, árbitros ni equipos. Los torneos en planeación quedan sin calendario,
     * sin horarios y sin árbitros a propósito. Una liga que ya existe se omite, así que es seguro correrlo varias veces.
     */
    /**
     * Liga pequeña desactivada (con su administrador) para probar la tabla, el filtro y el bloqueo de acceso.
     */
    private function seedInactiveLeague(): void
    {
        $name = self::INACTIVE_LEAGUE;

        if (League::query()->where('name', $name)->exists()) {
            return;
        }

        $admin = User::factory()->create(['user_code' => 'LIGAINA', 'phone' => $this->phone(), 'email' => 'liga.inactiva@example.com']);
        $admin->roles()->sync([RoleEnum::LEAGUE_ADMIN->value]);

        League::factory()->create(['admin_user_id' => $admin->id, 'name' => $name, 'status' => LeagueStatus::INACTIVE]);
    }

    private function seedDemoLeagues(): void
    {
        $managerIds = User::query()
            ->whereHas('roles', fn ($q) => $q->where('roles.id', RoleEnum::MANAGER->value))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach (self::DEMO_LEAGUES as $number => $spec) {
            $name = self::DEMO_LEAGUE_PREFIX.$number;

            if (League::query()->where('name', $name)->exists()) {
                continue;
            }

            DB::transaction(function () use ($number, $name, $spec, $managerIds): void {
                $admin = User::factory()->create(['user_code' => sprintf('LIGAD%02d', $number), 'phone' => $this->phone()]);
                $admin->roles()->sync([RoleEnum::LEAGUE_ADMIN->value]);
                $league = League::factory()->create(['admin_user_id' => $admin->id, 'name' => $name]);

                for ($field = 1; $field <= $spec['fields']; $field++) {
                    Field::factory()->create(['league_id' => $league->id, 'name' => "Cancha {$field}"]);
                }

                for ($i = 1; $i <= $spec['fields'] + 1; $i++) {
                    $referee = User::factory()->create(['user_code' => sprintf('ARBD%d%02d', $number, $i), 'phone' => $this->phone()]);
                    $referee->roles()->sync([RoleEnum::REFEREE->value]);
                    LeagueReferee::factory()->create(['league_id' => $league->id, 'user_id' => $referee->id]);
                }

                $teams = collect();

                for ($i = 0; $i < $spec['teams']; $i++) {
                    $teams->push(Team::factory()->create([
                        'league_id' => $league->id,
                        'name' => self::TEAM_NAMES[$i] ?? 'Equipo Extra '.($i + 1),
                        'manager_user_id' => $managerIds === [] ? null : $managerIds[($number * 7 + $i) % count($managerIds)],
                    ]));
                }

                foreach ($spec['tournaments'] as $slot => $scenario) {
                    $this->seedDemoTournament($league, $scenario, $slot, $teams);
                }
            });
        }
    }

    /**
     * Crea un torneo de ejemplo en la liga demo. `$slot` (0 a 2) elige el patrón de ventanas semanales del torneo.
     *
     * @param  Collection<int, Team>  $teams
     */
    private function seedDemoTournament(League $league, string $scenario, int $slot, Collection $teams): void
    {
        $make = fn (string $name, TournamentStatus $status, array $extra = []): Tournament => Tournament::factory()->status($status)->create([
            'league_id' => $league->id,
            'name' => $name,
            'gender' => TournamentGender::MIXED,
            'min_age' => null,
            'max_age' => null,
            'rounds' => 1,
            'start_date' => now()->toDateString(),
        ] + $extra);
        $register = function (Tournament $tournament, int $count, ?TournamentGroup $group = null) use ($teams): void {
            foreach ($teams->take($count) as $team) {
                Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id, 'group_id' => $group?->id]);
            }
        };
        $single = function (string $name, int $count, array $extra = []) use ($make, $register): array {
            $tournament = $make($name, TournamentStatus::IN_PROGRESS, $extra);
            $group = $tournament->groups()->firstOrFail();
            $register($tournament, $count, $group);

            return [$tournament, $group];
        };
        $played = fn (int $matchdays): int => $matchdays;

        switch ($scenario) {
            case 'groups':
                $tournament = $make('Torneo de Grupos', TournamentStatus::PLANNING, ['rounds' => 1, 'start_date' => now()->addMonths(2)->toDateString()]);
                $register($tournament, 8);

                break;

            case 'regular':
                // Calendario completo y horarios en el futuro, sin partidos jugados.
                [$tournament, $group] = $single('Torneo en Fase Regular', 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, fn (): int => -1);
                $this->seedPlayoff($tournament, 'Liguilla', [[$group, 1, 4]], null);

                break;

            case 'playoffs':
                // Fase regular jugada y cerrada; liguilla [2, 1]: semifinal 1 definida por penales, semifinal 2 a medias.
                [$tournament, $group] = $single('Torneo en Liguilla', 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $this->playRegularMatches($tournament);
                $playoff = $this->seedPlayoff($tournament, 'Liguilla', [[$group, 1, 4]], [2, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot, [$playoff], 3, false);
                $this->seedSemifinalResults($tournament->refresh(), $playoff);

                break;

            case 'four_groups':
                $tournament = $make('Torneo 4 Grupos', TournamentStatus::IN_PROGRESS);
                $groups = $this->seedGroups($tournament, $teams, ['Grupo A', 'Grupo B', 'Grupo C', 'Grupo D'], 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $this->playRegularMatches($tournament);
                $principal = $this->seedPlayoff($tournament, 'Liguilla Principal', array_map(fn (TournamentGroup $group) => [$group, 1, 2], $groups), [1, 2, 1]);
                $consolation = $this->seedPlayoff($tournament, 'Liguilla Consolación', array_map(fn (TournamentGroup $group) => [$group, 3, 4], $groups), [1, 2, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot, [$principal, $consolation], 4, false);

                break;

            case 'to_close':
                [$tournament, $group] = $single('Torneo por Cerrar', 8);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $this->playRegularMatches($tournament);
                $playoff = $this->seedPlayoff($tournament, 'Liguilla', [[$group, 1, 8]], [1, 2, 1]);
                $dates = $this->playoffDates($tournament, $slot, 4, false);
                $playoff->forceFill(['start_date' => $dates[0], 'round_dates' => $dates])->save();

                break;

            case 'tied':
                // El primero gana 1-0 a todos; el 2.º y el 3.º ganan 1-0 al 4.º y empatan 0-0 entre sí.
                [$tournament, $group] = $single('Torneo con Empate', 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $this->playRegularMatches($tournament, function (int $home, int $away): array {
                    $stronger = min($home, $away);

                    if ($stronger === 0 || ($stronger !== 3 && max($home, $away) === 3)) {
                        return $home < $away ? [1, 0] : [0, 1];
                    }

                    return [0, 0];
                });
                $this->seedPlayoff($tournament, 'Liguilla', [[$group, 1, 2]], null);

                break;

            case 'finished':
                [$tournament, $group] = $single('Torneo Finalizado', 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, fn (int $matchdays): int => $matchdays + 5);
                $this->playRegularMatches($tournament);
                $playoff = $this->seedPlayoff($tournament, 'Liguilla', [[$group, 1, 4]], [2, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot, [$playoff], 3, true);
                $this->playAllPlayoffMatches($tournament->refresh());
                $tournament->forceFill(['status' => TournamentStatus::FINISHED])->save();

                break;

            case 'finished_one':
                [$tournament, $group] = $single('Clausura 2026', 8);
                $this->seedScheduledCalendar($tournament, $league, $slot % 3, fn (int $matchdays): int => $matchdays + 5);
                $this->playRegularMatches($tournament);
                $playoff = $this->seedPlayoff($tournament, 'Liguilla', [[$group, 1, 4]], [2, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot % 3, [$playoff], 3, true);
                $this->finishTournament($tournament, '2026-01-12');

                break;

            case 'finished_two':
                [$tournament, $group] = $single('Apertura 2026', 8);
                $this->seedScheduledCalendar($tournament, $league, $slot % 3, fn (int $matchdays): int => $matchdays + 5);
                $this->playRegularMatches($tournament);
                $principal = $this->seedPlayoff($tournament, 'Liguilla Principal', [[$group, 1, 4]], [1, 1]);
                $consolation = $this->seedPlayoff($tournament, 'Liguilla Consolación', [[$group, 5, 8]], [1, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot % 3, [$principal, $consolation], 2, true);
                $this->finishTournament($tournament, '2026-07-06');

                break;

            case 'finished_groups':
                $tournament = $make('Clausura 2025', TournamentStatus::IN_PROGRESS);
                $groups = $this->seedGroups($tournament, $teams, ['Grupo A', 'Grupo B', 'Grupo C', 'Grupo D'], 4);
                $this->seedScheduledCalendar($tournament, $league, $slot % 3, fn (int $matchdays): int => $matchdays + 5);
                $this->playRegularMatches($tournament);
                $principal = $this->seedPlayoff($tournament, 'Liguilla Principal', array_map(fn (TournamentGroup $group) => [$group, 1, 2], $groups), [1, 2, 1]);
                $consolation = $this->seedPlayoff($tournament, 'Liguilla Consolación', array_map(fn (TournamentGroup $group) => [$group, 3, 4], $groups), [1, 2, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot % 3, [$principal, $consolation], 4, true);
                $this->finishTournament($tournament, '2025-01-13');

                break;

            case 'finished_none':
                // Sin liguillas el torneo pasa a finalizado directo desde la fase regular.
                [$tournament] = $single('Copa Verano 2024', 6);
                $this->seedScheduledCalendar($tournament, $league, $slot % 3, fn (int $matchdays): int => $matchdays + 5);
                $this->playRegularMatches($tournament);
                $this->finishTournament($tournament, '2024-06-03');

                break;

            case 'two_playoffs':
                [$tournament, $group] = $single('Torneo 2 Liguillas', 8);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $this->playRegularMatches($tournament);
                $principal = $this->seedPlayoff($tournament, 'Liguilla Principal', [[$group, 1, 4]], [1, 1]);
                $consolation = $this->seedPlayoff($tournament, 'Liguilla Consolación', [[$group, 5, 8]], [1, 1]);
                $this->closeAndSchedulePlayoffs($tournament, $league, $slot, [$principal, $consolation], 2, false);

                break;

            case 'withdrawal':
                // La primera jornada (la semana pasada) jugada, un partido por default y el último equipo dado de baja.
                [$tournament, $group] = $single('Torneo con Baja', 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, fn (): int => 1);
                $this->seedWithdrawal($tournament, $league, $group);

                break;

            case 'minimums':
                // Sin calendario (generarlo se rechaza por los partidos mínimos), pero con horarios guardados.
                [$tournament] = $single('Torneo Mínimos', 4, ['min_matches_for_playoffs' => 6]);
                $this->seedScheduleWindows($tournament, $league, now()->next(CarbonInterface::MONDAY)->toDateString(), $this->windowRows($slot, $league));

                break;

            case 'tied_ten':
                // Niveles por inscripción: empate entre el 1.º y el 2.º (no cruza la línea) y triple entre el 4.º, 5.º y 6.º (cruza Principal y Consolación).
                [$tournament, $group] = $single('Torneo 10 Equipos con Empates', 10);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $this->playRegularMatches($tournament, $this->scoreByLevel(fn (int $order): int => [0, 0, 1, 2, 2, 2, 3, 4, 5, 6][$order]));
                $this->seedPlayoff($tournament, 'Liguilla Principal', [[$group, 1, 4]], [1, 1]);
                $this->seedPlayoff($tournament, 'Liguilla Consolación', [[$group, 5, 8]], [1, 1]);

                break;

            case 'tied_groups':
                // Grupo A: empate 1.º-2.º; B: 2.º-3.º; C: triple 2.º-4.º; D: sin empates.
                $tournament = $make('Torneo Grupos con Empates', TournamentStatus::IN_PROGRESS);
                $groups = $this->seedGroups($tournament, $teams, ['Grupo A', 'Grupo B', 'Grupo C', 'Grupo D'], 4);
                $this->seedScheduledCalendar($tournament, $league, $slot, $played);
                $levels = [[0, 0, 1, 2], [0, 1, 1, 2], [0, 1, 1, 1], [0, 1, 2, 3]];
                $this->playRegularMatches($tournament, $this->scoreByLevel(fn (int $order): int => $levels[intdiv($order, 4)][$order % 4]));
                $this->seedPlayoff($tournament, 'Liguilla Principal', array_map(fn (TournamentGroup $group) => [$group, 1, 2], $groups), [1, 1, 1]);
                $this->seedPlayoff($tournament, 'Liguilla Consolación', array_map(fn (TournamentGroup $group) => [$group, 3, 4], $groups), [1, 1, 1]);

                break;

            default:
                // t25_planning, t25_to_close, t25_tied: 5 grupos de 5 equipos y liguilla de las posiciones 1 a 3 + mejor 4.º.
                $planning = $scenario === 't25_planning';
                $name = ['t25_planning' => 'Torneo 25 Equipos', 't25_to_close' => 'Torneo 25 por Cerrar', 't25_tied' => 'Torneo 25 con Empate'][$scenario];
                $tournament = $make($name, $planning ? TournamentStatus::PLANNING : TournamentStatus::IN_PROGRESS, $planning ? ['start_date' => now()->addMonths(3)->toDateString()] : []);
                $groups = $this->seedGroups($tournament, $teams, ['Grupo A', 'Grupo B', 'Grupo C', 'Grupo D', 'Grupo E'], 5);
                $playoff = $this->seedPlayoff($tournament, 'Liguilla', array_map(fn (TournamentGroup $group) => [$group, 1, 3], $groups), [1, 1, 1, 1]);
                $best = new PlayoffSource;
                $best->forceFill([
                    'playoff_group_id' => $playoff->id,
                    'kind' => PlayoffSource::KIND_BEST_OF_POSITION,
                    'source_group_id' => null,
                    'position_start' => 4,
                    'position_end' => 4,
                    'best_count' => 1,
                ])->save();

                if ($planning) {
                    break;
                }

                $this->seedScheduledCalendar($tournament, $league, $slot, $played);

                // «Por cerrar»: un mejor 4.º claro (el del último grupo gana su partido con más goles); «con empate»: todos los 4.º empatan.
                $this->playRegularMatches($tournament, $scenario === 't25_to_close' ? function (int $home, int $away): array {
                    $lower = min($home, $away);
                    $margin = ($lower % 5 === 3 && max($home, $away) % 5 === 4) ? intdiv($lower, 5) + 2 : 2;

                    return $home < $away ? [$margin, 0] : [0, $margin];
                } : null);
        }

    }

    /**
     * Juega toda la liguilla (si la hay), marca el torneo como finalizado y lo mueve en el tiempo (ver `moveToDate`).
     */
    private function finishTournament(Tournament $tournament, string $startDate): void
    {
        $this->playAllPlayoffMatches($tournament->refresh());
        $tournament->forceFill(['status' => TournamentStatus::FINISHED])->save();
        $this->moveToDate($tournament, $startDate);
    }

    /**
     * Desplaza el torneo en semanas completas (los partidos conservan su día de la semana) para que su primer partido
     * caiga en la semana de `$startDate`: fechas y horas de los partidos, fechas de rondas y de inicio de las liguillas.
     * El `start_date` del torneo queda en `$startDate`; de ahí sale el año del historial.
     */
    private function moveToDate(Tournament $tournament, string $startDate): void
    {
        $first = GameMatch::query()->where('tournament_id', $tournament->id)->whereNotNull('match_datetime')->min('match_datetime');
        $weeks = $first === null ? 0 : (int) round(CarbonImmutable::parse((string) $first)->startOfDay()->diffInDays(CarbonImmutable::parse($startDate), false) / 7);

        if ($weeks !== 0) {
            foreach (GameMatch::query()->where('tournament_id', $tournament->id)->get() as $match) {
                $match->forceFill([
                    'match_datetime' => $match->match_datetime?->copy()->addWeeks($weeks),
                    'original_match_datetime' => $match->original_match_datetime?->copy()->addWeeks($weeks),
                    'scheduled_date' => $match->scheduled_date?->copy()->addWeeks($weeks),
                ])->save();
            }

            foreach ($tournament->groups()->where('type', TournamentGroupType::PLAYOFF)->get() as $playoff) {
                $playoff->forceFill([
                    'start_date' => $playoff->start_date?->copy()->addWeeks($weeks),
                    'round_dates' => $playoff->round_dates === null ? null : array_map(
                        fn (string $date): string => CarbonImmutable::parse($date)->addWeeks($weeks)->toDateString(),
                        $playoff->round_dates,
                    ),
                ])->save();
            }
        }

        $tournament->forceFill(['start_date' => $startDate])->save();
    }

    /**
     * Marcadores para provocar empates exactos: gana 1-0 el de nivel menor y el mismo nivel empata 0-0, así que los
     * equipos del mismo nivel quedan iguales en todo (empate sin resolver) y el resto en posiciones distintas.
     *
     * @param  callable(int): int  $level  Orden de inscripción (0 = más antigua) → nivel.
     * @return callable(int, int): array{0: int, 1: int}
     */
    private function scoreByLevel(callable $level): callable
    {
        return function (int $home, int $away) use ($level): array {
            [$homeLevel, $awayLevel] = [$level($home), $level($away)];

            return $homeLevel === $awayLevel ? [0, 0] : ($homeLevel < $awayLevel ? [1, 0] : [0, 1]);
        };
    }

    /**
     * Quita el grupo automático y crea los grupos indicados con `$size` equipos cada uno (los primeros de `$teams`).
     *
     * @param  Collection<int, Team>  $teams
     * @param  list<string>  $names
     * @return list<TournamentGroup>
     */
    private function seedGroups(Tournament $tournament, Collection $teams, array $names, int $size): array
    {
        $tournament->groups()->where('name', TournamentGroup::DEFAULT_NAME)->delete();
        $groups = [];

        foreach ($names as $index => $name) {
            $group = new TournamentGroup;
            $group->forceFill(['tournament_id' => $tournament->id, 'name' => $name, 'type' => TournamentGroupType::REGULAR_STAGE])->save();
            $groups[] = $group;

            foreach ($teams->slice($index * $size, $size) as $team) {
                Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id, 'group_id' => $group->id]);
            }
        }

        return $groups;
    }

    /**
     * Filas de ventanas del patrón `$slot` en todas las canchas activas de la liga.
     *
     * @return list<array{0: int, 1: int, 2: string, 3: string}>
     */
    private function windowRows(int $slot, League $league): array
    {
        $count = $league->fields()->where('status', FieldStatus::ACTIVE)->count();
        $rows = [];

        foreach (self::WINDOW_PATTERNS[$slot] as [$weekday, $start, $end]) {
            for ($field = 0; $field < $count; $field++) {
                $rows[] = [$weekday, $field, $start, $end];
            }
        }

        return $rows;
    }

    /**
     * Genera el calendario de emparejamientos, guarda las ventanas del torneo, asigna fecha, hora y cancha con el
     * generador del sistema (que respeta lo ocupado por los torneos anteriores de la liga) y reparte árbitros.
     * `$weeksBack` recibe el número de jornadas y devuelve cuántas semanas antes del lunes de esta semana empieza el
     * calendario (negativo = en el futuro). Falla si algún partido queda sin horario.
     *
     * @param  callable(int): int  $weeksBack
     */
    private function seedScheduledCalendar(Tournament $tournament, League $league, int $slot, callable $weeksBack): void
    {
        app(MatchServiceInterface::class)->generate($tournament, false);

        $matchdays = (int) GameMatch::query()->where('tournament_id', $tournament->id)->max('matchday');
        $monday = now()->startOfWeek(CarbonInterface::MONDAY)->toImmutable()->subWeeks($weeksBack($matchdays));

        $this->seedScheduleWindows($tournament, $league, $monday->toDateString(), $this->windowRows($slot, $league));
        $tournament->forceFill(['start_date' => $monday->lt(now()) ? $monday->toDateString() : now()->toDateString()])->save();

        $result = app(ScheduleGeneratorServiceInterface::class)->generate(
            $tournament->refresh(),
            ScheduleGeneratorServiceInterface::MODE_BALANCED,
            ScheduleGeneratorServiceInterface::SCOPE_ALL,
            null,
        );

        if ($result['unscheduled'] !== 0) {
            throw new RuntimeException("«{$tournament->name}» quedó con {$result['unscheduled']} partidos sin horario: amplía sus ventanas.");
        }

        $this->assignReferees($league, $tournament);
    }

    /**
     * Marca como jugados todos los partidos del torneo (por defecto gana el de inscripción más antigua, 2-0).
     *
     * @param  (callable(int, int): array{0: int, 1: int})|null  $score  Orden de inscripción del local y del visitante → goles.
     */
    private function playRegularMatches(Tournament $tournament, ?callable $score = null): void
    {
        $strength = $tournament->registrations()->orderBy('id')->pluck('id')->flip();
        $score ??= fn (int $home, int $away) => $home < $away ? [2, 0] : [0, 2];

        foreach (GameMatch::query()->where('tournament_id', $tournament->id)->get() as $match) {
            [$homeGoals, $awayGoals] = $score($strength[$match->home_registration_id], $strength[$match->away_registration_id]);

            $match->forceFill(['status' => MatchStatus::PLAYED, 'home_score' => $homeGoals, 'away_score' => $awayGoals])->save();
        }
    }

    /**
     * Fechas semanales de las rondas de liguilla, en el día principal del patrón `$slot`, después del último partido
     * de fase regular (y, si no es `$past`, a partir de mañana).
     *
     * @return list<string>
     */
    private function playoffDates(Tournament $tournament, int $slot, int $count, bool $past): array
    {
        $last = CarbonImmutable::parse((string) GameMatch::query()->where('tournament_id', $tournament->id)->max('match_datetime'))->startOfDay();
        $from = $last->addDay();
        $tomorrow = now()->addDay()->startOfDay()->toImmutable();

        if (! $past && $from->lt($tomorrow)) {
            $from = $tomorrow;
        }

        while ($from->dayOfWeekIso !== self::WINDOW_PATTERNS[$slot][0][0]) {
            $from = $from->addDay();
        }

        return array_map(fn (int $week): string => $from->addWeeks($week)->toDateString(), range(0, $count - 1));
    }

    /**
     * Cierra la fase regular con las fechas por ronda, asigna hora y cancha a la liguilla con PlayoffScheduleService y
     * reparte árbitros.
     *
     * @param  list<TournamentGroup>  $playoffs
     */
    private function closeAndSchedulePlayoffs(Tournament $tournament, League $league, int $slot, array $playoffs, int $dates, bool $past): void
    {
        $roundDates = $this->playoffDates($tournament, $slot, $dates, $past);

        app(PlayoffServiceInterface::class)->close($tournament, array_map(
            fn (TournamentGroup $playoff): array => ['group_id' => $playoff->id, 'round_dates' => $roundDates],
            $playoffs,
        ));

        $result = app(PlayoffScheduleServiceInterface::class)->generate($tournament->refresh(), 'all', false);

        if ($result['unscheduled'] !== 0) {
            throw new RuntimeException("La liguilla de «{$tournament->name}» quedó con {$result['unscheduled']} partidos sin horario: amplía sus ventanas.");
        }

        $this->assignReferees($league, $tournament);
    }

    /**
     * Árbitro para cada partido del torneo con horario y sin árbitro: el activo de la liga con menos partidos que no
     * tenga otro partido de la liga que se traslape (de cualquier torneo).
     */
    private function assignReferees(League $league, Tournament $tournament): void
    {
        $referees = LeagueReferee::query()
            ->where('league_id', $league->id)
            ->where('status', LeagueRefereeStatus::ACTIVE)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->all();
        $durations = Tournament::query()->where('league_id', $league->id)->pluck('match_duration_minutes', 'id');
        $load = array_fill_keys($referees, 0);
        $busy = [];

        $assigned = GameMatch::query()->whereIn('tournament_id', $durations->keys())->whereNotNull('referee_user_id')->whereNotNull('match_datetime')->get();

        foreach ($assigned as $match) {
            $start = $match->match_datetime->getTimestamp();
            $busy[$match->referee_user_id][] = [$start, $start + $durations[$match->tournament_id] * 60];
            $load[$match->referee_user_id] = ($load[$match->referee_user_id] ?? 0) + 1;
        }

        $pending = GameMatch::query()->where('tournament_id', $tournament->id)->whereNotNull('match_datetime')->whereNull('referee_user_id')
            ->orderBy('match_datetime')->orderBy('id')->get();

        foreach ($pending as $match) {
            $start = $match->match_datetime->getTimestamp();
            $end = $start + $durations[$match->tournament_id] * 60;
            $candidates = $referees;
            usort($candidates, fn (int $a, int $b): int => [$load[$a], $a] <=> [$load[$b], $b]);

            $referee = null;

            foreach ($candidates as $candidate) {
                $overlaps = false;

                foreach ($busy[$candidate] ?? [] as [$from, $to]) {
                    if ($start < $to && $from < $end) {
                        $overlaps = true;

                        break;
                    }
                }

                if (! $overlaps) {
                    $referee = $candidate;

                    break;
                }
            }

            if ($referee === null) {
                throw new RuntimeException("No hay árbitro libre para un partido de «{$tournament->name}» en {$league->name}.");
            }

            $match->forceFill(['referee_user_id' => $referee])->save();
            $busy[$referee][] = [$start, $end];
            $load[$referee]++;
        }
    }

    /**
     * Jornada 1 jugada, un partido de la 2 ganado por default porque un equipo no se presentó y el último equipo dado
     * de baja: uno de sus partidos pendientes se resuelve por default y los demás siguen pendientes (con horario y árbitro).
     */
    private function seedWithdrawal(Tournament $tournament, League $league, TournamentGroup $group): void
    {
        $matchService = app(MatchServiceInterface::class);
        $withdrawn = $tournament->registrations()->orderBy('id')->get()->last();
        $matches = GameMatch::query()->where('tournament_id', $tournament->id)->orderBy('matchday')->orderBy('id')->get();

        foreach ($matches->where('matchday', 1) as $match) {
            $matchService->recordResult($tournament, $match, 2, 1);
        }

        $noShow = $matches->where('matchday', 2)->first(fn (GameMatch $match) => $withdrawn instanceof Registration
            && $match->home_registration_id !== $withdrawn->id && $match->away_registration_id !== $withdrawn->id);

        if ($noShow instanceof GameMatch) {
            $matchService->registerWalkover($tournament, $noShow, (int) $noShow->home_registration_id, 'No se presentó a la hora del partido.', $league->admin_user_id);
        }

        if (! $withdrawn instanceof Registration) {
            return;
        }

        app(RegistrationChangeServiceInterface::class)->withdraw($tournament->refresh(), $withdrawn, 'El equipo abandonó el torneo.', (int) $league->admin_user_id);

        $pending = GameMatch::query()->where('tournament_id', $tournament->id)->where('status', MatchStatus::SCHEDULED)
            ->where(fn ($query) => $query->where('home_registration_id', $withdrawn->id)->orWhere('away_registration_id', $withdrawn->id))
            ->orderBy('matchday')->first();

        if ($pending instanceof GameMatch) {
            $matchService->registerWalkover($tournament->refresh(), $pending, $withdrawn->id, 'Equipo dado de baja.', (int) $league->admin_user_id);
        }
    }
}
