<?php

namespace App\Providers;

use App\Interfaces\AnalyticsRepositoryInterface;
use App\Interfaces\AttendanceCorrectionRepositoryInterface;
use App\Interfaces\AttendanceRepositoryInterface;
use App\Interfaces\AuthRepositoryInterface;
use App\Interfaces\BankInformationRepositoryInterface;
use App\Interfaces\DashboardRepositoryInterface;
use App\Interfaces\EmergencyContactRepositoryInterface;
use App\Interfaces\HolidayCalendarRepositoryInterface;
use App\Interfaces\HybridWorkScheduleRepositoryInterface;
use App\Interfaces\JobInformationRepositoryInterface;
use App\Interfaces\LeaveEntitlementRepositoryInterface;
use App\Interfaces\LeaveRequestRepositoryInterface;
use App\Interfaces\LicenseRepositoryInterface;
use App\Interfaces\MeetingRepositoryInterface;
use App\Interfaces\OptionRepositoryInterface;
use App\Interfaces\OvertimeRepositoryInterface;
use App\Interfaces\PayrollAnalyticsRepositoryInterface;
use App\Interfaces\PayrollNotificationRepositoryInterface;
use App\Interfaces\PayrollReadinessRepositoryInterface;
use App\Interfaces\PayrollReconciliationRepositoryInterface;
use App\Interfaces\PayrollReportRepositoryInterface;
use App\Interfaces\PayrollRepositoryInterface;
use App\Interfaces\PerformanceFeedbackRepositoryInterface;
use App\Interfaces\PerformanceGoalRepositoryInterface;
use App\Interfaces\PerformanceReviewRepositoryInterface;
use App\Interfaces\ProjectRepositoryInterface;
use App\Interfaces\ProjectTaskRepositoryInterface;
use App\Interfaces\StaffMemberProfileRepositoryInterface;
use App\Interfaces\TeamRepositoryInterface;
use App\Interfaces\ThrPayrollRepositoryInterface;
use App\Interfaces\UserRepositoryInterface;
use App\Repositories\AnalyticsRepository;
use App\Repositories\AttendanceCorrectionRepository;
use App\Repositories\AttendanceRepository;
use App\Repositories\AuthRepository;
use App\Repositories\BankInformationRepository;
use App\Repositories\DashboardRepository;
use App\Repositories\EmergencyContactRepository;
use App\Repositories\HolidayCalendarRepository;
use App\Repositories\HybridWorkScheduleRepository;
use App\Repositories\JobInformationRepository;
use App\Repositories\LeaveEntitlementRepository;
use App\Repositories\LeaveRequestRepository;
use App\Repositories\LicenseRepository;
use App\Repositories\MeetingRepository;
use App\Repositories\OptionRepository;
use App\Repositories\OvertimeRepository;
use App\Repositories\PayrollAnalyticsRepository;
use App\Repositories\PayrollNotificationRepository;
use App\Repositories\PayrollReadinessRepository;
use App\Repositories\PayrollReconciliationRepository;
use App\Repositories\PayrollReportRepository;
use App\Repositories\PayrollRepository;
use App\Repositories\PerformanceFeedbackRepository;
use App\Repositories\PerformanceGoalRepository;
use App\Repositories\PerformanceReviewRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\ProjectTaskRepository;
use App\Repositories\StaffMemberProfileRepository;
use App\Repositories\TeamRepository;
use App\Repositories\ThrPayrollRepository;
use App\Repositories\UserRepository;
use Illuminate\Support\ServiceProvider;

class RepositoryServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AnalyticsRepositoryInterface::class, AnalyticsRepository::class);
        $this->app->bind(AttendanceCorrectionRepositoryInterface::class, AttendanceCorrectionRepository::class);
        $this->app->bind(AttendanceRepositoryInterface::class, AttendanceRepository::class);
        $this->app->bind(AuthRepositoryInterface::class, AuthRepository::class);
        $this->app->bind(BankInformationRepositoryInterface::class, BankInformationRepository::class);
        $this->app->bind(DashboardRepositoryInterface::class, DashboardRepository::class);
        $this->app->bind(EmergencyContactRepositoryInterface::class, EmergencyContactRepository::class);
        $this->app->bind(StaffMemberProfileRepositoryInterface::class, StaffMemberProfileRepository::class);
        $this->app->bind(JobInformationRepositoryInterface::class, JobInformationRepository::class);
        $this->app->bind(HybridWorkScheduleRepositoryInterface::class, HybridWorkScheduleRepository::class);
        $this->app->bind(HolidayCalendarRepositoryInterface::class, HolidayCalendarRepository::class);
        $this->app->bind(LeaveEntitlementRepositoryInterface::class, LeaveEntitlementRepository::class);
        $this->app->bind(LeaveRequestRepositoryInterface::class, LeaveRequestRepository::class);
        $this->app->bind(LicenseRepositoryInterface::class, LicenseRepository::class);
        $this->app->bind(MeetingRepositoryInterface::class, MeetingRepository::class);
        $this->app->bind(OptionRepositoryInterface::class, OptionRepository::class);
        $this->app->bind(OvertimeRepositoryInterface::class, OvertimeRepository::class);
        $this->app->bind(PayrollRepositoryInterface::class, PayrollRepository::class);
        $this->app->bind(ThrPayrollRepositoryInterface::class, ThrPayrollRepository::class);
        $this->app->bind(PayrollAnalyticsRepositoryInterface::class, PayrollAnalyticsRepository::class);
        $this->app->bind(PayrollNotificationRepositoryInterface::class, PayrollNotificationRepository::class);
        $this->app->bind(PayrollReadinessRepositoryInterface::class, PayrollReadinessRepository::class);
        $this->app->bind(PayrollReconciliationRepositoryInterface::class, PayrollReconciliationRepository::class);
        $this->app->bind(PayrollReportRepositoryInterface::class, PayrollReportRepository::class);
        $this->app->bind(ProjectRepositoryInterface::class, ProjectRepository::class);
        $this->app->bind(ProjectTaskRepositoryInterface::class, ProjectTaskRepository::class);
        $this->app->bind(TeamRepositoryInterface::class, TeamRepository::class);
        $this->app->bind(UserRepositoryInterface::class, UserRepository::class);
        $this->app->bind(PerformanceReviewRepositoryInterface::class, PerformanceReviewRepository::class);
        $this->app->bind(PerformanceGoalRepositoryInterface::class, PerformanceGoalRepository::class);
        $this->app->bind(PerformanceFeedbackRepositoryInterface::class, PerformanceFeedbackRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
