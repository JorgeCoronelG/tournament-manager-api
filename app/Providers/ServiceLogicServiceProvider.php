<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class ServiceLogicServiceProvider extends ServiceProvider
{
    public const INTERFACE_SERVICE_NAMESPACE = 'App\Contracts\Services\\';

    public const IMPLEMENT_SERVICE_NAMESPACE = 'App\Services\\';

    /** @var array<string, string> Interfaz => implementación (nombres relativos a Contracts y Services) */
    protected array $services = [
        'AuthServiceInterface' => 'AuthService',
        'LeagueServiceInterface' => 'LeagueService',
        'PasswordResetServiceInterface' => 'PasswordResetService',
        'RoleServiceInterface' => 'RoleService',
        'UserServiceInterface' => 'UserService',
        'TournamentServiceInterface' => 'TournamentService',
        'TournamentSummaryServiceInterface' => 'TournamentSummaryService',
        'FieldServiceInterface' => 'FieldService',
        'LeagueRefereeServiceInterface' => 'LeagueRefereeService',
        'TeamServiceInterface' => 'TeamService',
        'RegistrationServiceInterface' => 'RegistrationService',
        'PlayerServiceInterface' => 'PlayerService',
        'RosterServiceInterface' => 'RosterService',
        'GroupServiceInterface' => 'GroupService',
        'MatchServiceInterface' => 'MatchService',
        'MatchLiveNoticeServiceInterface' => 'MatchLiveNoticeService',
        'MatchReminderServiceInterface' => 'MatchReminderService',
        'MatchOutcomeServiceInterface' => 'MatchOutcomeService',
        'SanctionServiceInterface' => 'SanctionService',
        'SanctionProgressServiceInterface' => 'SanctionProgressService',
        'SuspensionServiceInterface' => 'SuspensionService',
        'StandingServiceInterface' => 'StandingService',
        'PlayoffServiceInterface' => 'PlayoffService',
        'ScheduleServiceInterface' => 'ScheduleService',
        'ScheduleGeneratorServiceInterface' => 'ScheduleGeneratorService',
        'MatchScheduleServiceInterface' => 'MatchScheduleService',
        'PlayoffScheduleServiceInterface' => 'PlayoffScheduleService',
        'AgendaServiceInterface' => 'AgendaService',
        'RegistrationChangeServiceInterface' => 'RegistrationChangeService',
        'TeamBanServiceInterface' => 'TeamBanService',
        'DashboardServiceInterface' => 'DashboardService',
        'PlanServiceInterface' => 'PlanService',
        'LeaguePlanServiceInterface' => 'LeaguePlanService',
        'DiscountServiceInterface' => 'DiscountService',
        'BillingServiceInterface' => 'BillingService',
        'BillingPeriodSyncServiceInterface' => 'BillingPeriodSyncService',
        'BillingAdjustmentServiceInterface' => 'BillingAdjustmentService',
        'BillingPaymentServiceInterface' => 'BillingPaymentService',
        'BillingNotificationServiceInterface' => 'BillingNotificationService',
        'SettingServiceInterface' => 'SettingService',
        'TournamentBillingAccessServiceInterface' => 'TournamentBillingAccessService',
        'LogoProcessorInterface' => 'LogoImageProcessor',
        'PhotoProcessorInterface' => 'PhotoImageProcessor',
        'SignupServiceInterface' => 'SignupService',
        'ProfileServiceInterface' => 'ProfileService',
        'FeedServiceInterface' => 'FeedService',
        'PlayerProfileServiceInterface' => 'PlayerProfileService',
        'ManagerTeamSummaryServiceInterface' => 'ManagerTeamSummaryService',
        'RefereeMatchServiceInterface' => 'RefereeMatchService',
        'BlockedIdentityServiceInterface' => 'BlockedIdentityService',
        'AccountDeletionServiceInterface' => 'AccountDeletionService',
    ];

    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {
        foreach ($this->services as $interface => $implementation) {
            $this->app->bind(self::INTERFACE_SERVICE_NAMESPACE.$interface,
                self::IMPLEMENT_SERVICE_NAMESPACE.$implementation);
        }
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        //
    }
}
