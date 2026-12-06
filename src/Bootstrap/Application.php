<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Database\Connection;
use App\Database\ConnectionFactory;
use App\Database\DatabaseBackup;
use App\Database\Migrator;
use App\Database\PdoTransaction;
use App\Domain\AccountRequestAttempts;
use App\Domain\AccountRequestRepository;
use App\Domain\AccountRequestThrottle;
use App\Domain\ApproveAccountRequest;
use App\Domain\AuditRepository;
use App\Domain\AuditTrail;
use App\Domain\RejectAccountRequest;
use App\Domain\RequestAccount;
use App\Domain\SessionHumanCheck;
use App\Domain\BookingService;
use App\Domain\BookingServiceFactory;
use App\Domain\ClinicCalendar;
use App\Domain\OpenUrgentReview;
use App\Domain\NotificationFeedRepository;
use App\Domain\NotificationRetentionRepository;
use App\Domain\NotificationRetentionService;
use App\Domain\OperationalAppointmentRepository;
use App\Domain\NotificationQueueRepository;
use App\Domain\RestoreDrillRepository;
use App\Domain\SaveOperationalAppointment;
use App\Domain\OutboxRepository;
use App\Domain\RetentionPolicy;
use App\Domain\RetentionSchedule;
use App\Domain\RetentionSweepFactory;
use App\Domain\RetentionSweepSet;
use App\Domain\IdempotencyStore;
use App\Domain\AcknowledgeUrgentCase;
use App\Domain\AppointmentRepository;
use App\Domain\AdvanceUrgentCoordination;
use App\Domain\ApproveForScheduling;
use App\Domain\BookAppointment;
use App\Domain\CancelAppointment;
use App\Domain\ChangeUserRole;
use App\Domain\CloseUrgentCase;
use App\Domain\CreateUserAccount;
use App\Domain\DocumentRepository;
use App\Domain\DocumentStorage;
use App\Domain\DocumentWorkspace;
use App\Domain\DocumentWorkspaceFactory;
use App\Domain\PatientRelationshipRepository;
use App\Domain\ReferralAccessPolicy;
use App\Domain\ReferralAccessResolver;
use App\Domain\ReferralRetentionRepository;
use App\Domain\ReferralRetentionService;
use App\Domain\ReferralTrackingLink;
use App\Domain\ReassignClinicalPriority;
use App\Domain\ReviewQuarantinedDocument;
use App\Domain\DocumentAccessService;
use App\Domain\TrackingTokenRepository;
use App\Domain\UploadReferralDocument;
use App\Domain\VerifyPhysician;
use App\Domain\EscalateUrgentCase;
use App\Domain\RecordUrgentContactAttempt;
use App\Domain\RecordUrgentDecision;
use App\Domain\PhysicianProfileRepository;
use App\Domain\ClinicalAssessmentRepository;
use App\Domain\ConsentRepository;
use App\Domain\RecordClinicalAssessment;
use App\Domain\VerifyGuardianAuthority;
use App\Domain\AddLaboratoryDestination;
use App\Domain\LaboratoryDestinationRepository;
use App\Domain\ChangePractitionerCredentialStatus;
use App\Domain\ClinicalPrivileges;
use App\Domain\EscalationReadiness;
use App\Domain\EscalationRouteRepository;
use App\Domain\RecordEscalationRoute;
use App\Domain\RetireEscalationRoute;
use App\Domain\VerifyEscalationRoute;
use App\Domain\EndPractitionerPrivilege;
use App\Domain\GrantPractitionerPrivilege;
use App\Domain\PractitionerCredentialRepository;
use App\Domain\RecordClinicalDecision;
use App\Domain\RecordPractitionerCredential;
use App\Domain\RecordProcedureConsent;
use App\Domain\WithdrawConsent;
use App\Domain\ContentRepository;
use App\Domain\PublishContent;
use App\Domain\WithdrawContent;
use App\Domain\ScheduleWorkspace;
use App\Domain\ScheduleWorkspaceFactory;
use App\Domain\ScheduleRepository;
use App\Domain\ScheduleBoard;
use App\Domain\RescheduleAppointment;
use App\Storage\FileSignatureScanner;
use App\Storage\FilesystemDocumentStorage;
use App\Domain\RegisterUrgentCase;
use App\Domain\ProcedureMilestoneRepository;
use App\Domain\ProcedureRepository;
use App\Domain\RecordProcedureMilestone;
use App\Domain\ReferralRepository;
use App\Domain\SaveReferralDraft;
use App\Domain\SubmitDraft;
use App\Domain\RetentionRepository;
use App\Domain\SubmitElectiveReferral;
use App\Domain\Transaction;
use App\Domain\TriageReferral;
use App\Domain\UrgentCaseRepository;
use App\Domain\RetentionService;
use App\Domain\ClinicalDocumentRetentionRepository;
use App\Domain\ClinicalDocumentRetentionService;
use App\Domain\DispatchRunRepository;
use App\Domain\DispatchRunRetentionRepository;
use App\Domain\DispatchRunRetentionService;
use App\Domain\ProcedureConsentRetentionRepository;
use App\Domain\ProcedureConsentRetentionService;
use App\Domain\SecurityAuditRetentionRepository;
use App\Domain\SecurityAuditRetentionService;
use App\Domain\UserRepository;
use App\Notifications\BrevoTransport;
use App\Notifications\MisconfiguredTransport;
use App\Notifications\CurlHttpClient;
use App\Notifications\HttpTransport;
use App\Notifications\LogTransport;
use App\Notifications\NotificationSettings;
use App\Notifications\NotificationTransport;
use App\Notifications\OutboxDispatcher;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Response;
use App\Http\RouteAccess;
use App\Http\Router;
use App\Repositories\PdoAppointmentRepository;
use App\Repositories\PdoAuditRepository;
use App\Repositories\PdoAuditTrail;
use App\Repositories\PdoBookingRepository;
use App\Repositories\PdoClinicCalendar;
use App\Repositories\PdoDocumentRepository;
use App\Repositories\PdoNotificationRetentionRepository;
use App\Repositories\PdoOperationalAppointmentRepository;
use App\Repositories\PdoClinicalDocumentRetentionRepository;
use App\Repositories\PdoDispatchRunRepository;
use App\Repositories\PdoDispatchRunRetentionRepository;
use App\Repositories\PdoSecurityAuditRetentionRepository;
use App\Repositories\PdoNotificationQueueRepository;
use App\Repositories\PdoRestoreDrillRepository;
use App\Repositories\PdoReferralRetentionRepository;
use App\Repositories\PdoTrackingTokenRepository;
use App\Repositories\PdoClinicalAssessmentRepository;
use App\Repositories\PdoConsentRepository;
use App\Repositories\PdoAccountRequestAttempts;
use App\Repositories\PdoAccountRequestRepository;
use App\Repositories\PdoContentRepository;
use App\Repositories\PdoLaboratoryDestinationRepository;
use App\Repositories\PdoNotificationFeed;
use App\Repositories\PdoIdempotencyStore;
use App\Repositories\PdoOutboxRepository;
use App\Repositories\PdoPatientRelationshipRepository;
use App\Repositories\PdoPhysicianProfileRepository;
use App\Repositories\PdoEscalationRouteRepository;
use App\Repositories\PdoPractitionerCredentialRepository;
use App\Repositories\PdoProcedureConsentRetentionRepository;
use App\Repositories\PdoProcedureMilestoneRepository;
use App\Repositories\PdoProcedureRepository;
use App\Repositories\PdoUrgentCaseRepository;
use App\Domain\ResourceAdminRepository;
use App\Domain\ResourceBlockRepository;
use App\Repositories\PdoReferralRepository;
use App\Repositories\PdoResourceAdminRepository;
use App\Repositories\PdoResourceBlockRepository;
use App\Repositories\PdoRetentionRepository;
use App\Repositories\PdoScheduleRepository;
use App\Repositories\PdoUserRepository;
use App\Security\Auth;
use App\Security\Gate;
use App\Security\PasswordHasher;
use App\Support\AssetVersions;
use App\Support\Diagnostics;
use App\Support\DiagnosticsFactory;
use App\Support\Logger;
use App\Support\LogReader;
use App\Support\View;
use App\Validation\Validator;
use DateTimeZone;
use LogicException;
use PDO;
use RuntimeException;

/**
 * Composition root: the only place that knows how the pieces are wired.
 *
 * The database connection is lazy so public pages and the router can be
 * exercised without a database being available.
 */
final class Application implements
    BookingServiceFactory,
    ScheduleWorkspaceFactory,
    DocumentWorkspaceFactory,
    DiagnosticsFactory,
    ConnectionFactory,
    RetentionSweepFactory
{
    private readonly ServiceRegistry $registry;

    private function __construct(ServiceRegistry $registry)
    {
        $this->registry = $registry;
    }
/**
     * `$notificationSettings` exists for callers that already know how notifications
     * are configured — a test asserting what production does, and nothing else at
     * present. Live callers pass nothing and the settings are read from the
     * environment, so behaviour is unchanged.
     */
    public static function boot(string $root, ?NotificationSettings $notificationSettings = null): self
    {
        Env::load($root . '/.env');

        $config = new Config($root);
        date_default_timezone_set($config->timezone());

        // `asset()` needs a document root to read the modification times it versions. It is set
        // here, from the same Config the rest of the application reads, rather than guessed from
        // `dirname(__DIR__)` inside the helper: a second source of truth for where the release
        // lives is the defect R-08 removed from the console, and this is the same shape of bug.
        AssetVersions::useRoot($config->publicRoot());

        // A production host that is misconfigured should fail here, once, with a message — not on
        // the first request that happens to reach the code the misconfiguration affects. In
        // practice that meant `APP_DEBUG=true` serving stack traces and `SESSION_SECURE=false`
        // issuing a cookie the browser will not send, both of which look like working software
        // until somebody notices. `config:check` prints the same findings for a host that cannot
        // boot; this throws so a boot that would serve traffic badly serves none instead.
        $configurationErrors = ConfigurationCheck::errors(ConfigurationCheck::inspect($config));

        if ($configurationErrors !== []) {
            throw new RuntimeException(
                'This configuration cannot serve traffic:' . PHP_EOL . '  - '
                . implode(PHP_EOL . '  - ', $configurationErrors)
                . PHP_EOL . 'Run `php bin/console config:check` for the full report.'
            );
        }

        $router = new Router();

        $application = new self(new ServiceRegistry(
            $config,
            new View($config->root('templates'), ['appName' => $config->appName()]),
            $router,
            new Logger($config->root('var/logs'), $config->logLevel()),
            $notificationSettings,
        ));

        // The authoriser needs the application that has just been built, so it is
        // installed after construction rather than captured before it exists.
        $router->authorizeWith(
            static function (RouteAccess $access) use ($application): void {
                if ($access->permission !== null) {
                    $application->gate()->authorize($access->permission);

                    return;
                }

                $application->gate()->authenticate();
            },
        );

        // A console run gets the same correlation id an HTTP request does, so `retention:purge` and
        // the request that triggered it can be told apart in the log without guessing from timestamps.
        $application->logger()->withRequestId($application->requestId());

        /** @var callable(Application): void $routes */
        $routes = require $root . '/routes/web.php';
        $routes($application);

        return $application;
    }

    public function handle(Request $request): Response
    {
        return $this->registry->handle($request);
    }

    public function router(): Router
    {
        return $this->registry->router();
    }

    public function view(): View
    {
        return $this->registry->view();
    }

    public function config(): Config
    {
        return $this->registry->config();
    }

    public function logger(): Logger
    {
        return $this->registry->logger();
    }

    public function root(string $path = ''): string
    {
        return $this->registry->root($path);
    }

    public function pdo(): PDO
    {
        return $this->registry->pdo();
    }

    public function transaction(): Transaction
    {
        return $this->registry->transaction();
    }

    public function referrals(): ReferralRepository
    {
        return $this->registry->referrals();
    }

    public function recordClinicalDecision(): RecordClinicalDecision
    {
        return $this->registry->recordClinicalDecision();
    }

    public function triageReferral(): TriageReferral
    {
        return $this->registry->triageReferral();
    }

    public function approveForScheduling(): ApproveForScheduling
    {
        return $this->registry->approveForScheduling();
    }

    public function reassignClinicalPriority(): ReassignClinicalPriority
    {
        return $this->registry->reassignClinicalPriority();
    }

    public function consents(): ConsentRepository
    {
        return $this->registry->consents();
    }

    public function clinicalAssessments(): ClinicalAssessmentRepository
    {
        return $this->registry->clinicalAssessments();
    }

    public function recordClinicalAssessment(): RecordClinicalAssessment
    {
        return $this->registry->recordClinicalAssessment();
    }

    public function verifyGuardianAuthority(): VerifyGuardianAuthority
    {
        return $this->registry->verifyGuardianAuthority();
    }

    public function notificationFeed(): NotificationFeedRepository
    {
        return $this->registry->notificationFeed();
    }

    public function content(): ContentRepository
    {
        return $this->registry->content();
    }

    public function publishContent(): PublishContent
    {
        return $this->registry->publishContent();
    }

    public function withdrawContent(): WithdrawContent
    {
        return $this->registry->withdrawContent();
    }

    public function laboratories(): LaboratoryDestinationRepository
    {
        return $this->registry->laboratories();
    }

    public function addLaboratoryDestination(): AddLaboratoryDestination
    {
        return $this->registry->addLaboratoryDestination();
    }

    public function practitionerCredentials(): PractitionerCredentialRepository
    {
        return $this->registry->practitionerCredentials();
    }

    public function clinicalPrivileges(): ClinicalPrivileges
    {
        return $this->registry->clinicalPrivileges();
    }

    public function recordPractitionerCredential(): RecordPractitionerCredential
    {
        return $this->registry->recordPractitionerCredential();
    }

    public function changeCredentialStatus(): ChangePractitionerCredentialStatus
    {
        return $this->registry->changeCredentialStatus();
    }

    public function grantPractitionerPrivilege(): GrantPractitionerPrivilege
    {
        return $this->registry->grantPractitionerPrivilege();
    }

    public function endPractitionerPrivilege(): EndPractitionerPrivilege
    {
        return $this->registry->endPractitionerPrivilege();
    }

    public function escalationRoutes(): EscalationRouteRepository
    {
        return $this->registry->escalationRoutes();
    }

    public function escalationReadiness(): EscalationReadiness
    {
        return $this->registry->escalationReadiness();
    }

    public function recordEscalationRoute(): RecordEscalationRoute
    {
        return $this->registry->recordEscalationRoute();
    }

    public function verifyEscalationRoute(): VerifyEscalationRoute
    {
        return $this->registry->verifyEscalationRoute();
    }

    public function retireEscalationRoute(): RetireEscalationRoute
    {
        return $this->registry->retireEscalationRoute();
    }

    public function recordProcedureConsent(): RecordProcedureConsent
    {
        return $this->registry->recordProcedureConsent();
    }

    public function withdrawConsent(): WithdrawConsent
    {
        return $this->registry->withdrawConsent();
    }

    public function urgentCases(): UrgentCaseRepository
    {
        return $this->registry->urgentCases();
    }

    public function registerUrgentCase(): RegisterUrgentCase
    {
        return $this->registry->registerUrgentCase();
    }

    public function acknowledgeUrgentCase(): AcknowledgeUrgentCase
    {
        return $this->registry->acknowledgeUrgentCase();
    }

    public function saveReferralDraft(): SaveReferralDraft
    {
        return $this->registry->saveReferralDraft();
    }

    public function submitDraft(): SubmitDraft
    {
        return $this->registry->submitDraft();
    }

    public function procedures(): ProcedureRepository
    {
        return $this->registry->procedures();
    }

    public function physicians(): PhysicianProfileRepository
    {
        return $this->registry->physicians();
    }

    public function changeUserRole(): ChangeUserRole
    {
        return $this->registry->changeUserRole();
    }

    public function createUserAccount(): CreateUserAccount
    {
        return $this->registry->createUserAccount();
    }

    public function verifyPhysician(): VerifyPhysician
    {
        return $this->registry->verifyPhysician();
    }

    public function relationships(): PatientRelationshipRepository
    {
        return $this->registry->relationships();
    }

    public function appointments(): AppointmentRepository
    {
        return $this->registry->appointments();
    }

    public function schedule(): ScheduleRepository
    {
        return $this->registry->schedule();
    }

    public function resourceBlocks(): ResourceBlockRepository
    {
        return $this->registry->resourceBlocks();
    }

    public function resourceAdmin(): ResourceAdminRepository
    {
        return $this->registry->resourceAdmin();
    }

    public function scheduleBoard(): ScheduleBoard
    {
        return $this->registry->scheduleBoard();
    }

    public function rescheduleAppointment(): RescheduleAppointment
    {
        return $this->registry->rescheduleAppointment();
    }

    public function cancelAppointment(): CancelAppointment
    {
        return $this->registry->cancelAppointment();
    }

    public function scheduleWorkspace(): ScheduleWorkspace
    {
        return $this->registry->scheduleWorkspace();
    }

    public function bookAppointment(): BookAppointment
    {
        return $this->registry->bookAppointment();
    }

    public function procedureMilestones(): ProcedureMilestoneRepository
    {
        return $this->registry->procedureMilestones();
    }

    public function recordProcedureMilestone(): RecordProcedureMilestone
    {
        return $this->registry->recordProcedureMilestone();
    }

    public function recordUrgentContactAttempt(): RecordUrgentContactAttempt
    {
        return $this->registry->recordUrgentContactAttempt();
    }

    public function escalateUrgentCase(): EscalateUrgentCase
    {
        return $this->registry->escalateUrgentCase();
    }

    public function closeUrgentCase(): CloseUrgentCase
    {
        return $this->registry->closeUrgentCase();
    }

    public function openUrgentReview(): OpenUrgentReview
    {
        return $this->registry->openUrgentReview();
    }

    public function advanceUrgentCoordination(): AdvanceUrgentCoordination
    {
        return $this->registry->advanceUrgentCoordination();
    }

    public function recordUrgentDecision(): RecordUrgentDecision
    {
        return $this->registry->recordUrgentDecision();
    }

    public function idempotency(): IdempotencyStore
    {
        return $this->registry->idempotency();
    }

    public function submitReferral(): SubmitElectiveReferral
    {
        return $this->registry->submitReferral();
    }

    public function users(): UserRepository
    {
        return $this->registry->users();
    }

    public function accountRequests(): AccountRequestRepository
    {
        return $this->registry->accountRequests();
    }

    public function accountRequestAttempts(): AccountRequestAttempts
    {
        return $this->registry->accountRequestAttempts();
    }

    public function accountRequestThrottle(): AccountRequestThrottle
    {
        return $this->registry->accountRequestThrottle();
    }

    public function requestAccount(): RequestAccount
    {
        return $this->registry->requestAccount();
    }

    public function approveAccountRequest(): ApproveAccountRequest
    {
        return $this->registry->approveAccountRequest();
    }

    public function rejectAccountRequest(): RejectAccountRequest
    {
        return $this->registry->rejectAccountRequest();
    }

    public function auth(): Auth
    {
        return $this->registry->auth();
    }

    public function gate(): Gate
    {
        return $this->registry->gate();
    }

    public function outbox(): OutboxRepository
    {
        return $this->registry->outbox();
    }

    public function dispatcher(): OutboxDispatcher
    {
        return $this->registry->dispatcher();
    }

    public function transport(): NotificationTransport
    {
        return $this->registry->transport();
    }

    public function retentionRepository(): RetentionRepository
    {
        return $this->registry->retentionRepository();
    }

    public function retention(): RetentionService
    {
        return $this->registry->retention();
    }

    public function retentionSchedule(): RetentionSchedule
    {
        return $this->registry->retentionSchedule();
    }

    public function sweep(?int $days): RetentionSweepSet
    {
        return $this->registry->sweep($days);
    }

    public function referralAccess(): ReferralAccessResolver
    {
        return $this->registry->referralAccess();
    }

    public function documentStorage(): DocumentStorage
    {
        return $this->registry->documentStorage();
    }

    public function documents(): DocumentRepository
    {
        return $this->registry->documents();
    }

    public function trackingTokens(): TrackingTokenRepository
    {
        return $this->registry->trackingTokens();
    }

    public function trackingLink(): ReferralTrackingLink
    {
        return $this->registry->trackingLink();
    }

    public function documentWorkspace(): DocumentWorkspace
    {
        return $this->registry->documentWorkspace();
    }

    public function referralRetention(): ReferralRetentionService
    {
        return $this->registry->referralRetention();
    }

    public function notificationRetention(int $days): NotificationRetentionService
    {
        return $this->registry->notificationRetention($days);
    }

    public function notificationQueue(): NotificationQueueRepository
    {
        return $this->registry->notificationQueue();
    }

    public function clinicalDocumentRetention(int $days): ClinicalDocumentRetentionService
    {
        return $this->registry->clinicalDocumentRetention($days);
    }

    public function dispatchRunRetention(int $days): DispatchRunRetentionService
    {
        return $this->registry->dispatchRunRetention($days);
    }

    public function securityAuditRetention(int $days): SecurityAuditRetentionService
    {
        return $this->registry->securityAuditRetention($days);
    }

    public function procedureConsentRetention(int $days): ProcedureConsentRetentionService
    {
        return $this->registry->procedureConsentRetention($days);
    }

    public function dispatchRuns(): DispatchRunRepository
    {
        return $this->registry->dispatchRuns();
    }

    public function restoreDrills(): RestoreDrillRepository
    {
        return $this->registry->restoreDrills();
    }

    public function operationalAppointments(): OperationalAppointmentRepository
    {
        return $this->registry->operationalAppointments();
    }

    public function saveOperationalAppointment(): SaveOperationalAppointment
    {
        return $this->registry->saveOperationalAppointment();
    }

    public function audit(): AuditRepository
    {
        return $this->registry->audit();
    }

    public function auditTrail(): AuditTrail
    {
        return $this->registry->auditTrail();
    }

    public function requestId(): string
    {
        return $this->registry->requestId();
    }

    public function logReader(): LogReader
    {
        return $this->registry->logReader();
    }

    public function migrator(): Migrator
    {
        return $this->registry->migrator();
    }

    public function backups(): DatabaseBackup
    {
        return $this->registry->backups();
    }

    public function diagnostics(): Diagnostics
    {
        return $this->registry->diagnostics();
    }

    public function calendar(): ClinicCalendar
    {
        return $this->registry->calendar();
    }

    public function bookings(): BookingService
    {
        return $this->registry->bookings();
    }

    public function bookingService(): BookingService
    {
        return $this->registry->bookingService();
    }
}
