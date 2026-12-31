<?php

use App\Core\Enum\Role as RoleEnum;
use App\Http\Controllers\Api\AccountDeletionController;
use App\Http\Controllers\Api\AgendaController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingAdjustmentController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BillingPaymentController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DiscountController;
use App\Http\Controllers\Api\FeedController;
use App\Http\Controllers\Api\FieldController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\LeagueBillingController;
use App\Http\Controllers\Api\LeagueController;
use App\Http\Controllers\Api\LeaguePlanController;
use App\Http\Controllers\Api\ManagerRosterController;
use App\Http\Controllers\Api\MatchController;
use App\Http\Controllers\Api\MatchScheduleController;
use App\Http\Controllers\Api\MyLeagueController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\PlayerController;
use App\Http\Controllers\Api\PlayerProfileController;
use App\Http\Controllers\Api\PlayerRosterRequestController;
use App\Http\Controllers\Api\PlayoffController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\RefereeController;
use App\Http\Controllers\Api\RefereeMatchController;
use App\Http\Controllers\Api\RegistrationChangeController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RosterController;
use App\Http\Controllers\Api\SanctionController;
use App\Http\Controllers\Api\ScheduleConfigController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\SignupController;
use App\Http\Controllers\Api\StandingController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TournamentController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Registro propio de jugadores desde la app móvil.
Route::post('/register', [SignupController::class, 'store'])->middleware('throttle:register');
// Revisa correo, celular y contraseña antes de la selfie (no crea nada).
Route::post('/register/check', [SignupController::class, 'check'])->middleware('throttle:register-check');

Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:forgot-password');
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:reset-password');
Route::post('/activate-account', [PasswordResetController::class, 'activateAccount'])->middleware('throttle:activate-account');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/user', [AuthController::class, 'me']);

    Route::put('/user/password', [AuthController::class, 'changePassword'])->middleware('throttle:change-password');

    // App móvil: el jugador, delegado o árbitro elimina su cuenta con su contraseña (administradores: 403).
    Route::delete('/user', [AccountDeletionController::class, 'destroyOwn'])->middleware('throttle:change-password');

    // App móvil, Mi perfil: editar el celular y cambiar la foto (selfie). Responden como GET /user.
    Route::patch('/user', [ProfileController::class, 'update'])->middleware('throttle:update-profile');
    Route::post('/user/photo', [ProfileController::class, 'updatePhoto'])->middleware('throttle:update-profile');

    // App móvil: delegado o árbitro que también quiere jugar (teléfono, fecha, rama y selfie).
    Route::post('/user/player-profile', [SignupController::class, 'becomePlayer'])
        ->middleware(['permission:'.RoleEnum::MANAGER->value.','.RoleEnum::REFEREE->value, 'throttle:register']);

    // App móvil: token de notificaciones push del celular (al entrar y al cerrar sesión).
    Route::post('/push-tokens', [PushTokenController::class, 'store']);
    Route::delete('/push-tokens', [PushTokenController::class, 'destroy']);

    // App móvil, todos los roles: Inicio y Tabla. El servicio solo deja ver torneos de las ligas del usuario (404).
    Route::prefix('/feed')->group(function (): void {
        Route::get('/', [FeedController::class, 'home']);
        Route::get('/results', [FeedController::class, 'results']);
        Route::get('/week', [FeedController::class, 'week']);
        Route::get('/calendar', [FeedController::class, 'calendar']);
        Route::get('/matches/{match}', [FeedController::class, 'match'])->whereNumber('match');
        Route::get('/tournaments/{tournament}/stats', [FeedController::class, 'stats'])->whereNumber('tournament');
    });
});

// App móvil, rol Delegado: plantilla por solicitudes. El servicio comprueba que el equipo sea suyo (403).
Route::middleware(['auth:sanctum', 'permission:'.RoleEnum::MANAGER->value])->prefix('/manager')->group(function (): void {
    Route::get('/registrations', [ManagerRosterController::class, 'registrations']);
    Route::get('/registrations/{registration}/roster', [ManagerRosterController::class, 'roster'])->whereNumber('registration');
    Route::get('/registrations/{registration}/summary', [ManagerRosterController::class, 'summary'])->whereNumber('registration');
    Route::post('/registrations/{registration}/roster', [ManagerRosterController::class, 'store'])
        ->whereNumber('registration')->middleware('throttle:referee-lookup');
    Route::patch('/registrations/{registration}/roster/{roster}/cancel', [ManagerRosterController::class, 'cancel'])
        ->whereNumber(['registration', 'roster'])->scopeBindings();
    Route::get('/player-lookup', [ManagerRosterController::class, 'lookup'])->middleware('throttle:referee-lookup');
});

// App móvil, rol Jugador: su QR, equipos y próximos partidos ("Mi QR") y sus solicitudes de plantilla.
// El servicio comprueba que la solicitud sea suya (403).
Route::middleware(['auth:sanctum', 'permission:'.RoleEnum::PLAYER->value])->prefix('/player')->group(function (): void {
    Route::get('/me', [PlayerProfileController::class, 'show']);
    Route::get('/roster-requests', [PlayerRosterRequestController::class, 'index']);
    Route::post('/roster-requests/{roster}/accept', [PlayerRosterRequestController::class, 'accept'])->whereNumber('roster');
    Route::post('/roster-requests/{roster}/reject', [PlayerRosterRequestController::class, 'reject'])->whereNumber('roster');
});

// App móvil, rol Árbitro: sus partidos, la plantilla para validar sin internet y el envío de lo registrado en la
// cancha. El servicio comprueba que el partido sea suyo (403).
Route::middleware(['auth:sanctum', 'permission:'.RoleEnum::REFEREE->value])->prefix('/referee')->group(function (): void {
    Route::get('/matches', [RefereeMatchController::class, 'index']);
    Route::get('/matches/{match}/rosters', [RefereeMatchController::class, 'rosters'])->whereNumber('match');
    Route::post('/matches/{match}/sync', [RefereeMatchController::class, 'sync'])->whereNumber('match')->middleware('throttle:referee-sync');
});

Route::middleware(['auth:sanctum', 'permission:'.RoleEnum::SUPERADMIN->value.','.RoleEnum::LEAGUE_ADMIN->value])->group(function (): void {
    Route::get('/my-leagues', [MyLeagueController::class, 'index']);

    // Recursos de una liga (torneos, árbitros, canchas, equipos...): siempre anidados bajo
    // /leagues/{league}/... y filtrados por esa liga, nunca por un league_id del body.
    Route::middleware('league.access')->prefix('/leagues/{league}')->group(function (): void {
        Route::get('/dashboard/summary', [DashboardController::class, 'leagueSummary']);
        Route::get('/limits', [LeagueController::class, 'limits']);
        // Solo lectura para el encargado; asignar, cambiar y quitar son del superadmin (grupo de abajo).
        Route::get('/plans', [LeaguePlanController::class, 'index']);
        Route::get('/billing/upcoming', [BillingController::class, 'leagueUpcoming']);
        Route::get('/billing', [LeagueBillingController::class, 'index']);
        Route::get('/billing/tournaments', [LeagueBillingController::class, 'tournaments']);
        Route::get('/billing/access', [LeagueBillingController::class, 'access']);

        Route::get('/referees', [RefereeController::class, 'index']);
        Route::post('/referees', [RefereeController::class, 'store']);
        Route::get('/referees/lookup', [RefereeController::class, 'lookup'])->middleware('throttle:referee-lookup');
        Route::post('/referees/attach', [RefereeController::class, 'attach'])->middleware('throttle:referee-lookup');
        Route::put('/referees/{user}', [RefereeController::class, 'update'])->whereNumber('user');
        Route::patch('/referees/{user}/status', [RefereeController::class, 'updateStatus'])->whereNumber('user');
        Route::delete('/referees/{user}', [RefereeController::class, 'destroy'])->whereNumber('user');
        Route::post('/referees/{user}/resend-invitation', [RefereeController::class, 'resendInvitation'])
            ->whereNumber('user')->middleware('throttle:resend-invitation');

        // Fuera de scopeBindings: el jugador no es hijo de la liga; el servicio comprueba que tenga roster en ella.
        Route::get('/players', [PlayerController::class, 'index']);
        Route::get('/players/{player}', [PlayerController::class, 'show'])->whereNumber('player');
        Route::post('/players/{player}/ban', [PlayerController::class, 'ban'])->whereNumber('player');
        Route::post('/players/{player}/unban', [PlayerController::class, 'unban'])->whereNumber('player');
        Route::patch('/players/{player}/gender', [PlayerController::class, 'updateGender'])->whereNumber('player');

        // Agenda de toda la liga (todos sus torneos).
        Route::get('/agenda', [AgendaController::class, 'index']);
        Route::get('/agenda/unscheduled', [AgendaController::class, 'unscheduled']);

        // Fuera de scopeBindings y de /tournaments/{tournament}: el servicio comprueba que el partido sea de la liga.
        Route::patch('/matches/{match}/schedule', [MatchScheduleController::class, 'update'])->whereNumber('match')->middleware('tournament.billing');
        Route::post('/matches/{match}/swap-schedule', [MatchScheduleController::class, 'swap'])->whereNumber('match')->middleware('tournament.billing');
        Route::get('/matches/{match}/available-slots', [MatchScheduleController::class, 'availableSlots'])->whereNumber('match')->middleware('tournament.billing');
        Route::get('/matches/{match}/available-referees', [MatchScheduleController::class, 'availableReferees'])->whereNumber('match')->middleware('tournament.billing');

        // tournament.billing: un torneo suspendido por pagos solo deja ver, ver su facturación y finalizarlo.
        Route::middleware('tournament.billing')->scopeBindings()->group(function (): void {
            Route::get('/tournaments', [TournamentController::class, 'index']);
            // Antes de /tournaments/{tournament}: "history" no es un id.
            Route::get('/tournaments/history', [TournamentController::class, 'history']);
            Route::get('/tournaments/history/years', [TournamentController::class, 'historyYears']);
            Route::post('/tournaments', [TournamentController::class, 'store']);
            Route::get('/tournaments/{tournament}', [TournamentController::class, 'show'])->withoutMiddleware('tournament.billing');
            Route::get('/tournaments/{tournament}/billing', [LeagueBillingController::class, 'show'])->withoutMiddleware('tournament.billing');
            Route::get('/tournaments/{tournament}/summary', [TournamentController::class, 'summary']);
            Route::put('/tournaments/{tournament}', [TournamentController::class, 'update']);
            Route::patch('/tournaments/{tournament}/status', [TournamentController::class, 'updateStatus'])->name('leagues.tournaments.status');
            Route::delete('/tournaments/{tournament}', [TournamentController::class, 'destroy']);

            // assignments y random-assignment antes de /{group}: si no, se tomarían como el id de un grupo.
            Route::get('/tournaments/{tournament}/groups', [GroupController::class, 'index']);
            Route::post('/tournaments/{tournament}/groups', [GroupController::class, 'store']);
            Route::put('/tournaments/{tournament}/groups/assignments', [GroupController::class, 'assign']);
            Route::post('/tournaments/{tournament}/groups/random-assignment', [GroupController::class, 'randomAssignment']);
            Route::get('/tournaments/{tournament}/groups/{group}', [GroupController::class, 'show'])->whereNumber('group');
            Route::patch('/tournaments/{tournament}/groups/{group}', [GroupController::class, 'update'])->whereNumber('group');
            Route::delete('/tournaments/{tournament}/groups/{group}', [GroupController::class, 'destroy'])->whereNumber('group');

            // generate y schedule son rutas fijas: no hay /matches/{match}.
            Route::get('/tournaments/{tournament}/matches', [MatchController::class, 'index']);
            Route::get('/tournaments/{tournament}/matches/schedule', [MatchController::class, 'schedule']);
            Route::post('/tournaments/{tournament}/matches/generate', [MatchController::class, 'generate']);
            Route::delete('/tournaments/{tournament}/matches', [MatchController::class, 'destroy']);
            Route::patch('/tournaments/{tournament}/matches/{match}/result', [MatchController::class, 'updateResult'])->whereNumber('match');
            Route::post('/tournaments/{tournament}/matches/{match}/walkover', [MatchController::class, 'walkover'])->whereNumber('match');
            Route::delete('/tournaments/{tournament}/matches/{match}/result', [MatchController::class, 'destroyResult'])->whereNumber('match');

            Route::get('/tournaments/{tournament}/sanctions', [SanctionController::class, 'index']);
            Route::get('/tournaments/{tournament}/matches/{match}/sanctionable-players', [SanctionController::class, 'players'])->whereNumber('match');
            Route::post('/tournaments/{tournament}/matches/{match}/sanctions', [SanctionController::class, 'store'])->whereNumber('match');
            Route::put('/tournaments/{tournament}/sanctions/{sanction}', [SanctionController::class, 'update'])->whereNumber('sanction');
            Route::post('/tournaments/{tournament}/sanctions/{sanction}/lift', [SanctionController::class, 'lift'])->whereNumber('sanction');

            Route::get('/tournaments/{tournament}/close-regular-phase/preview', [PlayoffController::class, 'preview']);
            Route::post('/tournaments/{tournament}/close-regular-phase', [PlayoffController::class, 'close']);
            // {playoffSource} (no {source}): el binding con alcance busca la relación Tournament::playoffSources().
            Route::put('/tournaments/{tournament}/playoff-sources/{playoffSource}/manual-order', [PlayoffController::class, 'saveBestManualOrder'])->whereNumber('playoffSource');
            Route::delete('/tournaments/{tournament}/playoff-sources/{playoffSource}/manual-order', [PlayoffController::class, 'clearBestManualOrder'])->whereNumber('playoffSource');
            Route::get('/tournaments/{tournament}/playoffs', [PlayoffController::class, 'show']);

            Route::get('/tournaments/{tournament}/schedule-config', [ScheduleConfigController::class, 'show']);
            Route::put('/tournaments/{tournament}/schedule-config', [ScheduleConfigController::class, 'update']);
            Route::get('/tournaments/{tournament}/schedule-config/capacity', [ScheduleConfigController::class, 'capacity']);
            Route::post('/tournaments/{tournament}/schedule-config/capacity', [ScheduleConfigController::class, 'previewCapacity']);

            Route::post('/tournaments/{tournament}/schedule/preview', [ScheduleController::class, 'preview']);
            Route::post('/tournaments/{tournament}/schedule/generate', [ScheduleController::class, 'generate']);
            Route::delete('/tournaments/{tournament}/schedule', [ScheduleController::class, 'destroy']);

            Route::get('/tournaments/{tournament}/standings', [StandingController::class, 'index']);
            Route::put('/tournaments/{tournament}/standings/manual-order', [StandingController::class, 'saveManualOrder']);
            Route::delete('/tournaments/{tournament}/standings/manual-order', [StandingController::class, 'clearManualOrder']);

            // available-teams antes de /{registration}: si no, se tomaría como el id de una inscripción.
            Route::get('/tournaments/{tournament}/registrations', [RegistrationController::class, 'index']);
            Route::post('/tournaments/{tournament}/registrations', [RegistrationController::class, 'store']);
            Route::get('/tournaments/{tournament}/registrations/available-teams', [RegistrationController::class, 'availableTeams']);
            Route::delete('/tournaments/{tournament}/registrations/{registration}', [RegistrationController::class, 'destroy'])
                ->whereNumber('registration');

            // Baja y reemplazo de un equipo inscrito.
            Route::get('/tournaments/{tournament}/registrations/{registration}/withdraw/preview', [RegistrationChangeController::class, 'withdrawPreview'])
                ->whereNumber('registration');
            Route::get('/tournaments/{tournament}/registrations/{registration}/team-changes', [RegistrationChangeController::class, 'teamChanges'])
                ->whereNumber('registration');
            Route::post('/tournaments/{tournament}/registrations/{registration}/withdraw', [RegistrationChangeController::class, 'withdraw'])
                ->whereNumber('registration');
            Route::post('/tournaments/{tournament}/registrations/{registration}/replace', [RegistrationChangeController::class, 'replace'])
                ->whereNumber('registration');

            // Roster de una inscripción: solo consulta y moderación; las solicitudes son de la app.
            Route::get('/tournaments/{tournament}/registrations/{registration}/roster', [RosterController::class, 'index'])
                ->whereNumber('registration');
            Route::patch('/tournaments/{tournament}/registrations/{registration}/roster/{roster}/remove', [RosterController::class, 'remove'])
                ->whereNumber(['registration', 'roster']);
            Route::post('/tournaments/{tournament}/registrations/{registration}/roster/{roster}/rejoin', [RosterController::class, 'authorizeRejoin'])
                ->whereNumber(['registration', 'roster']);
            Route::delete('/tournaments/{tournament}/registrations/{registration}/roster/{roster}/rejoin', [RosterController::class, 'revokeRejoin'])
                ->whereNumber(['registration', 'roster']);

            Route::get('/fields', [FieldController::class, 'index']);
            Route::post('/fields', [FieldController::class, 'store']);
            Route::get('/fields/{field}', [FieldController::class, 'show']);
            Route::put('/fields/{field}', [FieldController::class, 'update']);
            Route::patch('/fields/{field}/status', [FieldController::class, 'updateStatus']);
            Route::delete('/fields/{field}', [FieldController::class, 'destroy']);

            Route::get('/teams', [TeamController::class, 'index']);
            Route::post('/teams', [TeamController::class, 'store']);
            // Antes de /teams/{team}: si no, "manager-lookup" se tomaría como el id de un equipo.
            Route::get('/teams/managers', [TeamController::class, 'managers']);
            Route::get('/teams/manager-lookup', [TeamController::class, 'managerLookup'])->middleware('throttle:referee-lookup');
            Route::get('/teams/{team}', [TeamController::class, 'show']);
            Route::put('/teams/{team}', [TeamController::class, 'update']);
            Route::patch('/teams/{team}/status', [TeamController::class, 'updateStatus']);
            Route::get('/teams/{team}/ban/preview', [TeamController::class, 'banPreview']);
            Route::delete('/teams/{team}', [TeamController::class, 'destroy']);
            Route::post('/teams/{team}/logo', [TeamController::class, 'uploadLogo']);
            Route::delete('/teams/{team}/logo', [TeamController::class, 'destroyLogo']);
            Route::put('/teams/{team}/manager', [TeamController::class, 'assignManager']);
            Route::patch('/teams/{team}/manager', [TeamController::class, 'updateManager']);
            Route::delete('/teams/{team}/manager', [TeamController::class, 'destroyManager']);
            Route::post('/teams/{team}/manager/resend-invitation', [TeamController::class, 'resendManagerInvitation'])
                ->middleware('throttle:resend-invitation');
        });
    });
});

Route::middleware(['auth:sanctum', 'permission:'.RoleEnum::SUPERADMIN->value])->group(function (): void {
    Route::get('/roles', [RoleController::class, 'index']);

    Route::get('/dashboard/summary', [DashboardController::class, 'summary']);

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::get('/users/{id}', [UserController::class, 'show']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::patch('/users/{id}/status', [UserController::class, 'updateStatus']);
    // Única forma de eliminar a un usuario: definitiva, anonimiza sus datos personales.
    Route::get('/users/{id}/account-deletion-preview', [AccountDeletionController::class, 'preview'])->whereNumber('id');
    Route::delete('/users/{id}/account', [AccountDeletionController::class, 'destroy'])->whereNumber('id');
    Route::post('/users/{id}/resend-invitation', [UserController::class, 'resendInvitation'])->middleware('throttle:resend-invitation');

    Route::get('/leagues', [LeagueController::class, 'index']);
    Route::post('/leagues', [LeagueController::class, 'store']);
    Route::get('/leagues/{id}', [LeagueController::class, 'show']);
    Route::put('/leagues/{id}', [LeagueController::class, 'update']);
    Route::patch('/leagues/{id}/status', [LeagueController::class, 'updateStatus']);
    Route::delete('/leagues/{id}', [LeagueController::class, 'destroy']);

    // Planes de una liga; el de otra liga responde 404.
    Route::scopeBindings()->prefix('/leagues/{league}/plans')->whereNumber(['league', 'leaguePlan'])->group(function (): void {
        Route::post('/', [LeaguePlanController::class, 'store']);
        Route::put('/{leaguePlan}', [LeaguePlanController::class, 'update']);
        Route::delete('/{leaguePlan}', [LeaguePlanController::class, 'destroy']);
    });

    // Catálogo de planes: sin DELETE, solo se desactivan.
    Route::get('/plans', [PlanController::class, 'index']);
    Route::post('/plans', [PlanController::class, 'store']);
    Route::get('/plans/{plan}', [PlanController::class, 'show'])->whereNumber('plan');
    Route::put('/plans/{plan}', [PlanController::class, 'update'])->whereNumber('plan');
    Route::patch('/plans/{plan}/status', [PlanController::class, 'updateStatus'])->whereNumber('plan');
    Route::post('/plans/{plan}/duplicate', [PlanController::class, 'duplicate'])->whereNumber('plan');

    // Catálogo de descuentos: sin DELETE, solo se desactivan.
    Route::get('/discounts', [DiscountController::class, 'index']);
    Route::post('/discounts', [DiscountController::class, 'store']);
    Route::get('/discounts/{discount}', [DiscountController::class, 'show'])->whereNumber('discount');
    Route::put('/discounts/{discount}', [DiscountController::class, 'update'])->whereNumber('discount');
    Route::patch('/discounts/{discount}/status', [DiscountController::class, 'updateStatus'])->whereNumber('discount');
    Route::post('/discounts/{discount}/duplicate', [DiscountController::class, 'duplicate'])->whereNumber('discount');

    // Facturación informativa: se calcula al consultar, no cobra ni guarda nada.
    Route::get('/billing', [BillingController::class, 'index']);
    Route::get('/billing/leagues', [BillingController::class, 'leagues']);
    Route::get('/billing/tournaments', [BillingController::class, 'tournaments']);
    Route::get('/billing/upcoming', [BillingController::class, 'upcoming']);
    Route::get('/tournaments/{tournament}/billing', [BillingController::class, 'show'])->whereNumber('tournament');

    // Ajuste manual del descuento de un periodo guardado; el periodo de otro torneo responde 404.
    Route::scopeBindings()->prefix('/tournaments/{tournament}/billing/periods/{period}/adjustment')->whereNumber(['tournament', 'period'])->group(function (): void {
        Route::put('/', [BillingAdjustmentController::class, 'update']);
        Route::delete('/', [BillingAdjustmentController::class, 'destroy']);
    });

    Route::post('/billing/payments', [BillingPaymentController::class, 'store']);
    Route::delete('/tournaments/{tournament}/billing/periods/{period}/payment', [BillingPaymentController::class, 'destroy'])
        ->whereNumber(['tournament', 'period'])->scopeBindings();
});
