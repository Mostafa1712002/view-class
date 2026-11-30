<?php

namespace App\Providers;

use App\Modules\Auth\Repositories\Contracts\SessionRepository;
use App\Modules\Auth\Repositories\Contracts\UserRepository;
use App\Modules\Auth\Repositories\EloquentSessionRepository;
use App\Modules\Auth\Repositories\EloquentUserRepository;
use App\Modules\Auth\Services\JwtService;
use App\Modules\Promotion\Repositories\Contracts\EnrollmentResultRepository;
use App\Modules\Promotion\Repositories\EloquentEnrollmentResultRepository;
use App\Modules\Books\Repositories\Contracts\BookRepository;
use App\Modules\Books\Repositories\EloquentBookRepository;
use App\Modules\Dashboard\Repositories\Contracts\DashboardStatsRepository;
use App\Modules\Dashboard\Repositories\EloquentDashboardStatsRepository;
use App\Modules\Profile\Repositories\Contracts\ProfileRepository;
use App\Modules\Profile\Repositories\EloquentProfileRepository;
use App\Modules\Scope\Repositories\Contracts\ScopeRepository;
use App\Modules\Scope\Repositories\EloquentScopeRepository;
use App\Modules\QuestionBanks\Repositories\Contracts\QuestionBankRepository;
use App\Modules\QuestionBanks\Repositories\EloquentQuestionBankRepository;
use App\Modules\QuestionBankCore\Repositories\Contracts\CompoundRepository;
use App\Modules\QuestionBankCore\Repositories\Contracts\PassageRepository;
use App\Modules\QuestionBankCore\Repositories\Contracts\QuestionRepository;
use App\Modules\QuestionBankCore\Repositories\Contracts\SkillRepository;
use App\Modules\QuestionBankCore\Repositories\Contracts\StandardRepository;
use App\Modules\QuestionBankCore\Repositories\Contracts\WeekRepository;
use App\Modules\QuestionBankCore\Repositories\EloquentCompoundRepository;
use App\Modules\QuestionBankCore\Repositories\EloquentWeekRepository;
use App\Modules\QuestionBankCore\Repositories\EloquentPassageRepository;
use App\Modules\QuestionBankCore\Repositories\EloquentQuestionRepository;
use App\Modules\QuestionBankCore\Repositories\EloquentSkillRepository;
use App\Modules\QuestionBankCore\Repositories\EloquentStandardRepository;
use App\Modules\GradeReports\Repositories\Contracts\GradeReportRepository;
use App\Modules\GradeReports\Repositories\EloquentGradeReportRepository;
use App\Modules\Lessons\Repositories\Contracts\LessonRepository;
use App\Modules\Lessons\Repositories\EloquentLessonRepository;
use App\Modules\Libraries\Repositories\Contracts\LibraryItemRepository;
use App\Modules\Libraries\Repositories\Contracts\LibraryRepository;
use App\Modules\Libraries\Repositories\EloquentLibraryItemRepository;
use App\Modules\Libraries\Repositories\EloquentLibraryRepository;
use App\Modules\SchoolBranches\Repositories\Contracts\SchoolBranchRepository;
use App\Modules\SchoolBranches\Repositories\EloquentSchoolBranchRepository;
use App\Modules\SmsServices\Repositories\Contracts\SmsSettingsRepository;
use App\Modules\SmsServices\Repositories\EloquentSmsSettingsRepository;
use App\Modules\Subjects\Repositories\Contracts\SubjectRepository;
use App\Modules\Subjects\Repositories\EloquentSubjectRepository;
use App\Modules\TeacherMaterials\Repositories\Contracts\TeacherMaterialRepository;
use App\Modules\TeacherMaterials\Repositories\EloquentTeacherMaterialRepository;
use App\Modules\Users\Repositories\Contracts\AdminRepository;
use App\Modules\Users\Repositories\Contracts\ParentRepository;
use App\Modules\Users\Repositories\Contracts\StudentRepository;
use App\Modules\Users\Repositories\Contracts\TeacherRepository;
use App\Modules\Users\Repositories\Contracts\TeamRepository;
use App\Modules\Users\Repositories\EloquentTeamListRepository;
use App\Modules\Users\Repositories\EloquentAdminListRepository;
use App\Modules\Users\Repositories\EloquentParentListRepository;
use App\Modules\Users\Repositories\EloquentStudentListRepository;
use App\Modules\Users\Repositories\EloquentTeacherListRepository;
use App\Modules\Evaluation\Repositories\Contracts\EvaluationFormRepository;
use App\Modules\Evaluation\Repositories\Contracts\EvaluationRepository;
use App\Modules\Evaluation\Repositories\Contracts\ClassVisitRepository;
use App\Modules\Evaluation\Repositories\EloquentEvaluationFormRepository;
use App\Modules\Evaluation\Repositories\EloquentEvaluationRepository;
use App\Modules\Evaluation\Repositories\EloquentClassVisitRepository;
use App\Modules\Admissions\Repositories\Contracts\AdmissionRepository;
use App\Modules\Admissions\Repositories\EloquentAdmissionRepository;
use App\Modules\Appointments\Repositories\Contracts\AppointmentRepository;
use App\Modules\Appointments\Repositories\Contracts\AppointmentScheduleRepository;
use App\Modules\Appointments\Repositories\EloquentAppointmentRepository;
use App\Modules\Appointments\Repositories\EloquentAppointmentScheduleRepository;
use App\Modules\Support\Repositories\Contracts\SupportTicketRepository;
use App\Modules\Support\Repositories\EloquentSupportTicketRepository;
use App\Modules\SchoolCalendar\Repositories\Contracts\SchoolEventRepository;
use App\Modules\SchoolCalendar\Repositories\EloquentSchoolEventRepository;
use App\Modules\Discussion\Repositories\Contracts\DiscussionRepository;
use App\Modules\Discussion\Repositories\DiscussionEloquentRepository;
use App\Modules\VirtualClasses\Repositories\Contracts\VirtualClassRepositoryInterface;
use App\Modules\VirtualClasses\Repositories\VirtualClassRepository;
use App\Modules\SpecialEducation\Repositories\Contracts\SpecialEducationRepository;
use App\Modules\SpecialEducation\Repositories\EloquentSpecialEducationRepository;
use App\Modules\Certificates\Repositories\Contracts\CertificateRepository;
use App\Modules\Certificates\Repositories\EloquentCertificateRepository;
use App\Modules\Certificates\Repositories\Contracts\CertificateTemplateRepository;
use App\Modules\Certificates\Repositories\EloquentCertificateTemplateRepository;
use App\Modules\Portfolio\Repositories\Contracts\PortfolioEntryRepository;
use App\Modules\Portfolio\Repositories\EloquentPortfolioEntryRepository;
use App\Modules\Mail\Repositories\Contracts\MailboxRepository;
use App\Modules\Mail\Repositories\EloquentMailboxRepository;
use App\Modules\Surveys\Repositories\Contracts\SurveyRepository;
use App\Modules\Surveys\Repositories\EloquentSurveyRepository;
use App\Modules\Whatsapp\Repositories\Contracts\WhatsappSettingsRepository;
use App\Modules\Whatsapp\Repositories\EloquentWhatsappSettingsRepository;
use App\Modules\Whatsapp\Repositories\Contracts\RecipientRepository;
use App\Modules\Whatsapp\Repositories\EloquentRecipientRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Repositories\EloquentTeacherReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherActivityRepository;
use App\Modules\ReportsCenter\Repositories\EloquentTeacherActivityRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherScheduleRepository;
use App\Modules\ReportsCenter\Repositories\EloquentTeacherScheduleRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\StudentDetailsRepository;
use App\Modules\ReportsCenter\Repositories\EloquentStudentDetailsRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\PerformanceReportRepository;
use App\Modules\ReportsCenter\Repositories\EloquentPerformanceReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\PointsReportRepository;
use App\Modules\ReportsCenter\Repositories\EloquentPointsReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\LoginReportRepository;
use App\Modules\ReportsCenter\Repositories\EloquentLoginReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\AttendanceReportRepository;
use App\Modules\ReportsCenter\Repositories\EloquentAttendanceReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\PreferenceRepository;
use App\Modules\ReportsCenter\Repositories\EloquentPreferenceRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository as ReportScopeRepository;
use App\Modules\ReportsCenter\Repositories\EloquentScopeRepository as EloquentReportScopeRepository;
use App\Modules\Attendance\Repositories\Contracts\AttendanceRepository;
use App\Modules\Attendance\Repositories\EloquentAttendanceRepository;
use App\Modules\Announcements\Repositories\Contracts\AnnouncementRepository;
use App\Modules\Announcements\Repositories\EloquentAnnouncementRepository;
use App\Modules\Communications\Repositories\Contracts\ParentCrmRepository;
use App\Modules\Communications\Repositories\EloquentParentCrmRepository;
use App\Modules\Communications\Repositories\Contracts\ParentsContactRepository;
use App\Modules\Communications\Repositories\EloquentParentsContactRepository;
use App\Modules\EducationalSites\Repositories\Contracts\EducationalSiteRepository;
use App\Modules\EducationalSites\Repositories\EloquentEducationalSiteRepository;
use Illuminate\Support\ServiceProvider;

class RepositoryServiceProvider extends ServiceProvider
{
    public array $bindings = [
        UserRepository::class => EloquentUserRepository::class,
        SessionRepository::class => EloquentSessionRepository::class,
        DashboardStatsRepository::class => EloquentDashboardStatsRepository::class,
        ProfileRepository::class => EloquentProfileRepository::class,
        ScopeRepository::class => EloquentScopeRepository::class,
        StudentRepository::class => EloquentStudentListRepository::class,
        ParentRepository::class => EloquentParentListRepository::class,
        TeacherRepository::class => EloquentTeacherListRepository::class,
        AdminRepository::class => EloquentAdminListRepository::class,
        TeamRepository::class => EloquentTeamListRepository::class,
        SubjectRepository::class => EloquentSubjectRepository::class,
        TeacherMaterialRepository::class => EloquentTeacherMaterialRepository::class,
        BookRepository::class => EloquentBookRepository::class,
        QuestionBankRepository::class => EloquentQuestionBankRepository::class,
        // QB rebuild taxonomy (#248) — see .kiro/specs/qb-rebuild-foundation
        CompoundRepository::class => EloquentCompoundRepository::class,
        SkillRepository::class => EloquentSkillRepository::class,
        StandardRepository::class => EloquentStandardRepository::class,
        WeekRepository::class => EloquentWeekRepository::class,
        QuestionRepository::class => EloquentQuestionRepository::class,
        PassageRepository::class => EloquentPassageRepository::class,
        GradeReportRepository::class => EloquentGradeReportRepository::class,
        LessonRepository::class => EloquentLessonRepository::class,
        LibraryRepository::class => EloquentLibraryRepository::class,
        LibraryItemRepository::class => EloquentLibraryItemRepository::class,
        SchoolBranchRepository::class => EloquentSchoolBranchRepository::class,
        SmsSettingsRepository::class => EloquentSmsSettingsRepository::class,
        EvaluationFormRepository::class => EloquentEvaluationFormRepository::class,
        EvaluationRepository::class => EloquentEvaluationRepository::class,
        ClassVisitRepository::class => EloquentClassVisitRepository::class,
        AppointmentRepository::class         => EloquentAppointmentRepository::class,
        AppointmentScheduleRepository::class => EloquentAppointmentScheduleRepository::class,
        SupportTicketRepository::class        => EloquentSupportTicketRepository::class,
        SchoolEventRepository::class          => EloquentSchoolEventRepository::class,
        DiscussionRepository::class              => DiscussionEloquentRepository::class,
        VirtualClassRepositoryInterface::class   => VirtualClassRepository::class,
        SpecialEducationRepository::class        => EloquentSpecialEducationRepository::class,
        CertificateRepository::class             => EloquentCertificateRepository::class,
        CertificateTemplateRepository::class     => EloquentCertificateTemplateRepository::class,
        PortfolioEntryRepository::class          => EloquentPortfolioEntryRepository::class,
        MailboxRepository::class                 => EloquentMailboxRepository::class,
        SurveyRepository::class                  => EloquentSurveyRepository::class,
        WhatsappSettingsRepository::class        => EloquentWhatsappSettingsRepository::class,
        RecipientRepository::class               => EloquentRecipientRepository::class,
        StudentDetailsRepository::class => EloquentStudentDetailsRepository::class,
        PerformanceReportRepository::class => EloquentPerformanceReportRepository::class,
        PointsReportRepository::class => EloquentPointsReportRepository::class,
        LoginReportRepository::class => EloquentLoginReportRepository::class,
        AttendanceReportRepository::class => EloquentAttendanceReportRepository::class,
        PreferenceRepository::class => EloquentPreferenceRepository::class,
        ReportScopeRepository::class => EloquentReportScopeRepository::class,
        AttendanceRepository::class              => EloquentAttendanceRepository::class,
        AnnouncementRepository::class            => EloquentAnnouncementRepository::class,
        ParentsContactRepository::class          => EloquentParentsContactRepository::class,
        ParentCrmRepository::class               => EloquentParentCrmRepository::class,
        AdmissionRepository::class               => EloquentAdmissionRepository::class,
        EducationalSiteRepository::class         => EloquentEducationalSiteRepository::class,
        EnrollmentResultRepository::class        => EloquentEnrollmentResultRepository::class,
        \App\Modules\Promotion\Repositories\Contracts\PromotionRepository::class => \App\Modules\Promotion\Repositories\EloquentPromotionRepository::class,
        \App\Modules\Gamification\Repositories\Contracts\PointLedgerRepository::class => \App\Modules\Gamification\Repositories\EloquentPointLedgerRepository::class,
        \App\Modules\Gamification\Repositories\Contracts\PointSettingsRepository::class => \App\Modules\Gamification\Repositories\EloquentPointSettingsRepository::class,
        \App\Modules\Gamification\Repositories\Contracts\RewardRepository::class => \App\Modules\Gamification\Repositories\EloquentRewardRepository::class,
        // Special programs (#368) — implementations land with their feature tasks.
        \App\Modules\SpecialPrograms\Repositories\Contracts\SettingsRepository::class     => \App\Modules\SpecialPrograms\Repositories\EloquentSettingsRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\EnrollmentRepository::class   => \App\Modules\SpecialPrograms\Repositories\EloquentEnrollmentRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\GroupRepository::class        => \App\Modules\SpecialPrograms\Repositories\EloquentGroupRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\QuestionPoolRepository::class => \App\Modules\SpecialPrograms\Repositories\EloquentQuestionPoolRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\ExamRepository::class         => \App\Modules\SpecialPrograms\Repositories\EloquentExamRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\AttemptRepository::class      => \App\Modules\SpecialPrograms\Repositories\EloquentAttemptRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\ReportRepository::class       => \App\Modules\SpecialPrograms\Repositories\EloquentReportRepository::class,
        \App\Modules\SpecialPrograms\Repositories\Contracts\BankRepository::class         => \App\Modules\SpecialPrograms\Repositories\EloquentBankRepository::class,
        // Rawani hub
        \App\Modules\RawaniHub\Repositories\Contracts\PackageRepository::class => \App\Modules\RawaniHub\Repositories\EloquentPackageRepository::class,
        \App\Modules\RawaniHub\Repositories\Contracts\SubscriptionRepository::class => \App\Modules\RawaniHub\Repositories\EloquentSubscriptionRepository::class,
        \App\Modules\RawaniHub\Repositories\Contracts\PaymentRepository::class => \App\Modules\RawaniHub\Repositories\EloquentPaymentRepository::class,
        \App\Modules\RawaniHub\Repositories\Contracts\PlatformRepository::class => \App\Modules\RawaniHub\Repositories\EloquentPlatformRepository::class,
        \App\Modules\RawaniHub\Repositories\Contracts\PlatformAccountRepository::class => \App\Modules\RawaniHub\Repositories\EloquentPlatformAccountRepository::class,
        \App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository::class => \App\Modules\ViewClassSync\Repositories\EloquentViewClassSyncRepository::class,
    ];

    public function boot(): void
    {
        if (config('rawani_hub.enabled')) {
            $this->commands([
                \App\Modules\RawaniHub\Console\SyncPendingAccountsCommand::class,
                \App\Modules\RawaniHub\Console\ExpireSubscriptionsCommand::class,
                \App\Modules\RawaniHub\Console\ReconcilePaymentsCommand::class,
                \App\Modules\RawaniHub\Console\MirrorPlatformPeopleCommand::class,
            ]);
        }
    }

    public function register(): void
    {
        $this->app->bind(TeacherReportRepository::class, EloquentTeacherReportRepository::class);
        $this->app->bind(TeacherActivityRepository::class, EloquentTeacherActivityRepository::class);
        $this->app->bind(TeacherScheduleRepository::class, EloquentTeacherScheduleRepository::class);

        $this->app->singleton(JwtService::class, fn () => JwtService::create());
    }
}
