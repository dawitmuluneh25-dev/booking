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
use App\Domain\CompleteProcedureSession;
use App\Domain\EscalateUrgentCase;
use App\Domain\RecordPatientArrival;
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
    private ?PDO $pdo = null;

    private ?Transaction $transaction = null;

    private ?ReferralRepository $referrals = null;

    private ?IdempotencyStore $idempotency = null;

    private ?SubmitElectiveReferral $submitReferral = null;

    private ?RecordClinicalDecision $recordDecision = null;

    private ?TriageReferral $triageReferral = null;

    private ?ApproveForScheduling $approveForScheduling = null;

    private ?ReassignClinicalPriority $reassignPriority = null;

    private ?ConsentRepository $consents = null;

    private ?ClinicalAssessmentRepository $assessments = null;

    private ?RecordClinicalAssessment $recordAssessment = null;

    private ?VerifyGuardianAuthority $verifyGuardian = null;

    private ?LaboratoryDestinationRepository $laboratories = null;

    private ?PractitionerCredentialRepository $practitionerCredentials = null;

    private ?ClinicalPrivileges $clinicalPrivileges = null;

    private ?RecordPractitionerCredential $recordPractitionerCredential = null;

    private ?ChangePractitionerCredentialStatus $changeCredentialStatus = null;

    private ?GrantPractitionerPrivilege $grantPrivilege = null;

    private ?EndPractitionerPrivilege $endPrivilege = null;

    private ?EscalationRouteRepository $escalationRoutes = null;

    private ?EscalationReadiness $escalationReadiness = null;

    private ?RecordEscalationRoute $recordEscalationRoute = null;

    private ?VerifyEscalationRoute $verifyEscalationRoute = null;

    private ?RetireEscalationRoute $retireEscalationRoute = null;

    private ?AddLaboratoryDestination $addLaboratory = null;

    private ?RecordProcedureConsent $recordConsent = null;

    private ?WithdrawConsent $withdrawConsent = null;

    private ?UrgentCaseRepository $urgentCases = null;

    private ?AppointmentRepository $appointments = null;

    private ?PhysicianProfileRepository $physicians = null;

    private ?ChangeUserRole $changeUserRole = null;

    private ?CreateUserAccount $createUserAccount = null;

    private ?AccountRequestRepository $accountRequests = null;

    private ?AccountRequestAttempts $accountRequestAttempts = null;

    private ?AccountRequestThrottle $accountRequestThrottle = null;

    private ?RequestAccount $requestAccount = null;

    private ?ApproveAccountRequest $approveAccountRequest = null;

    private ?RejectAccountRequest $rejectAccountRequest = null;

    private ?VerifyPhysician $verifyPhysician = null;

    private ?PatientRelationshipRepository $relationships = null;

    private ?ScheduleRepository $schedule = null;

    private ?ScheduleBoard $scheduleBoard = null;

    private ?ResourceBlockRepository $resourceBlocks = null;

    private ?ResourceAdminRepository $resourceAdmin = null;

    private ?RescheduleAppointment $rescheduleAppointment = null;

    private ?CancelAppointment $cancelAppointment = null;

    private ?BookAppointment $bookAppointment = null;

    private ?ProcedureMilestoneRepository $procedureMilestones = null;

    private ?RecordProcedureMilestone $recordProcedureMilestone = null;

    private ?RecordPatientArrival $recordArrival = null;

    private ?CompleteProcedureSession $completeSession = null;

    private ?RecordUrgentContactAttempt $recordUrgentContact = null;

    private ?EscalateUrgentCase $escalateUrgent = null;

    private ?RegisterUrgentCase $registerUrgent = null;

    private ?AcknowledgeUrgentCase $acknowledgeUrgent = null;

    private ?CloseUrgentCase $closeUrgent = null;

    private ?RecordUrgentDecision $recordUrgentDecision = null;

    private ?AdvanceUrgentCoordination $advanceCoordination = null;

    private ?OpenUrgentReview $openReview = null;

    private ?ContentRepository $content = null;

    private ?NotificationFeedRepository $notificationFeed = null;

    private ?PublishContent $publishContent = null;

    private ?WithdrawContent $withdrawContent = null;

    private ?Kernel $kernel = null;

    private ?UserRepository $users = null;

    private ?Auth $auth = null;

    private ?Gate $gate = null;

    private ?OutboxRepository $outbox = null;

    private ?OutboxDispatcher $dispatcher = null;

    private ?LogReader $logReader = null;

    private ?Migrator $migrator = null;

    private ?DatabaseBackup $backups = null;

    private ?Diagnostics $diagnostics = null;

    private ?RetentionRepository $retentionRepository = null;

    private ?ClinicCalendar $calendar = null;

    private ?DocumentRepository $documents = null;

    private ?DocumentStorage $documentStorage = null;

    private ?TrackingTokenRepository $trackingTokens = null;

    private ?ReferralAccessResolver $referralAccess = null;

    private ?UploadReferralDocument $uploadDocument = null;

    private ?DocumentAccessService $documentAccess = null;

    private ?ReviewQuarantinedDocument $reviewDocument = null;

    private ?ReferralTrackingLink $trackingLink = null;

    private ?ReferralRetentionRepository $referralRetentionRepository = null;

    private ?NotificationRetentionRepository $notificationRetentionRepository = null;

    private ?OperationalAppointmentRepository $operationalAppointments = null;

    private ?RestoreDrillRepository $restoreDrills = null;

    private ?NotificationQueueRepository $notificationQueue = null;

    private ?DispatchRunRepository $dispatchRuns = null;

    private ?DispatchRunRetentionRepository $dispatchRunRetentionRepository = null;

    private ?SecurityAuditRetentionRepository $securityAuditRetentionRepository = null;

    private ?ClinicalDocumentRetentionRepository $clinicalDocumentRetentionRepository = null;

    private ?ProcedureConsentRetentionRepository $procedureConsentRetentionRepository = null;

    private ?AuditTrail $auditTrail = null;

    private ?ProcedureRepository $procedures = null;

    private ?SaveReferralDraft $saveDraft = null;

    private ?SubmitDraft $submitDraft = null;

    private ?string $requestId = null;

    private function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly Router $router,
        private readonly Logger $logger,
        private readonly ?NotificationSettings $notificationSettings = null,
    ) {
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

        $application = new self(
            $config,
            new View($config->root('templates'), ['appName' => $config->appName()]),
            $router,
            new Logger($config->root('var/logs')),
            $notificationSettings,
        );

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
        return $this->kernel()->handle($request);
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function view(): View
    {
        return $this->view;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function logger(): Logger
    {
        return $this->logger;
    }

    public function root(string $path = ''): string
    {
        return $this->config->root($path);
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= Connection::create($this->config->database());
    }

    /**
     * One unit of work per request. Repositories join it instead of opening their
     * own, so a command that writes across them commits or fails as a whole.
     */
    public function transaction(): Transaction
    {
        return $this->transaction ??= new PdoTransaction($this->pdo());
    }

    public function referrals(): ReferralRepository
    {
        return $this->referrals ??= new PdoReferralRepository($this->pdo(), $this->transaction());
    }

    public function recordClinicalDecision(): RecordClinicalDecision
    {
        return $this->recordDecision ??= new RecordClinicalDecision(
            $this->referrals(),
            new Validator(),
            $this->transaction(),
            $this->clinicalPrivileges(),
        );
    }

    public function triageReferral(): TriageReferral
    {
        return $this->triageReferral ??= new TriageReferral($this->referrals(), new Validator());
    }

    public function approveForScheduling(): ApproveForScheduling
    {
        return $this->approveForScheduling ??= new ApproveForScheduling($this->referrals());
    }

    public function reassignClinicalPriority(): ReassignClinicalPriority
    {
        return $this->reassignPriority ??= new ReassignClinicalPriority(
            $this->referrals(),
            new Validator(),
            $this->transaction(),
        );
    }

    /**
     * Consent records live beside the referral rather than inside it: a referral
     * reaching a terminal state must not take the record of what a patient agreed
     * with it (§18.1).
     */
    public function consents(): ConsentRepository
    {
        return $this->consents ??= new PdoConsentRepository($this->pdo());
    }

    public function clinicalAssessments(): ClinicalAssessmentRepository
    {
        return $this->assessments ??= new PdoClinicalAssessmentRepository($this->pdo());
    }

    public function recordClinicalAssessment(): RecordClinicalAssessment
    {
        return $this->recordAssessment ??= new RecordClinicalAssessment(
            $this->clinicalAssessments(),
            $this->referrals(),
            new Validator(),
            $this->transaction(),
        );
    }

    public function verifyGuardianAuthority(): VerifyGuardianAuthority
    {
        return $this->verifyGuardian ??= new VerifyGuardianAuthority($this->referrals(), new Validator());
    }

    public function notificationFeed(): NotificationFeedRepository
    {
        return $this->notificationFeed ??= new PdoNotificationFeed($this->pdo());
    }

    public function content(): ContentRepository
    {
        return $this->content ??= new PdoContentRepository($this->pdo());
    }

    public function publishContent(): PublishContent
    {
        return $this->publishContent ??= new PublishContent($this->content());
    }

    public function withdrawContent(): WithdrawContent
    {
        return $this->withdrawContent ??= new WithdrawContent($this->content());
    }

    public function laboratories(): LaboratoryDestinationRepository
    {
        return $this->laboratories ??= new PdoLaboratoryDestinationRepository($this->pdo());
    }

    public function addLaboratoryDestination(): AddLaboratoryDestination
    {
        return $this->addLaboratory ??= new AddLaboratoryDestination($this->laboratories());
    }

    /**
     * The credential register (Decision 6, AC-009).
     *
     * One instance per request, shared by the approval check and the screen that
     * writes it — the check reads it on every clinical approval.
     */
    public function practitionerCredentials(): PractitionerCredentialRepository
    {
        return $this->practitionerCredentials ??= new PdoPractitionerCredentialRepository($this->pdo());
    }

    public function clinicalPrivileges(): ClinicalPrivileges
    {
        return $this->clinicalPrivileges ??= new ClinicalPrivileges($this->practitionerCredentials());
    }

    public function recordPractitionerCredential(): RecordPractitionerCredential
    {
        return $this->recordPractitionerCredential ??= new RecordPractitionerCredential(
            $this->practitionerCredentials(),
            $this->users(),
            new Validator(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function changeCredentialStatus(): ChangePractitionerCredentialStatus
    {
        return $this->changeCredentialStatus ??= new ChangePractitionerCredentialStatus(
            $this->practitionerCredentials(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function grantPractitionerPrivilege(): GrantPractitionerPrivilege
    {
        return $this->grantPrivilege ??= new GrantPractitionerPrivilege(
            $this->practitionerCredentials(),
            $this->procedures(),
            $this->users(),
            new Validator(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function endPractitionerPrivilege(): EndPractitionerPrivilege
    {
        return $this->endPrivilege ??= new EndPractitionerPrivilege(
            $this->practitionerCredentials(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    /**
     * The escalation roster (Decision 4).
     *
     * One instance per request: the board asks it whether escalation is usable, and
     * the refusals ask it the same question through the same object rather than
     * re-deciding from the rows.
     */
    public function escalationRoutes(): EscalationRouteRepository
    {
        return $this->escalationRoutes ??= new PdoEscalationRouteRepository($this->pdo());
    }

    public function escalationReadiness(): EscalationReadiness
    {
        return $this->escalationReadiness ??= new EscalationReadiness($this->escalationRoutes());
    }

    public function recordEscalationRoute(): RecordEscalationRoute
    {
        return $this->recordEscalationRoute ??= new RecordEscalationRoute(
            $this->escalationRoutes(),
            new Validator(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function verifyEscalationRoute(): VerifyEscalationRoute
    {
        return $this->verifyEscalationRoute ??= new VerifyEscalationRoute(
            $this->escalationRoutes(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function retireEscalationRoute(): RetireEscalationRoute
    {
        return $this->retireEscalationRoute ??= new RetireEscalationRoute(
            $this->escalationRoutes(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function recordProcedureConsent(): RecordProcedureConsent
    {
        return $this->recordConsent ??= new RecordProcedureConsent(
            $this->consents(),
            $this->referrals(),
            new Validator(),
            $this->transaction(),
        );
    }

    public function withdrawConsent(): WithdrawConsent
    {
        return $this->withdrawConsent ??= new WithdrawConsent($this->consents(), new Validator());
    }

    public function urgentCases(): UrgentCaseRepository
    {
        return $this->urgentCases ??= new PdoUrgentCaseRepository($this->pdo(), $this->transaction());
    }

    public function registerUrgentCase(): RegisterUrgentCase
    {
        return $this->registerUrgent ??= new RegisterUrgentCase($this->urgentCases(), new Validator());
    }

    public function acknowledgeUrgentCase(): AcknowledgeUrgentCase
    {
        return $this->acknowledgeUrgent ??= new AcknowledgeUrgentCase($this->urgentCases());
    }

    public function saveReferralDraft(): SaveReferralDraft
    {
        return $this->saveDraft ??= new SaveReferralDraft($this->referrals(), $this->procedures());
    }

    public function submitDraft(): SubmitDraft
    {
        return $this->submitDraft ??= new SubmitDraft($this->referrals());
    }

    public function procedures(): ProcedureRepository
    {
        return $this->procedures ??= new PdoProcedureRepository($this->pdo());
    }

    public function physicians(): PhysicianProfileRepository
    {
        return $this->physicians ??= new PdoPhysicianProfileRepository($this->pdo(), $this->transaction());
    }

    public function changeUserRole(): ChangeUserRole
    {
        return $this->changeUserRole ??= new ChangeUserRole(
            $this->users(),
            $this->auditTrail(),
            $this->transaction(),
        );
    }

    public function createUserAccount(): CreateUserAccount
    {
        return $this->createUserAccount ??= new CreateUserAccount(
            $this->users(),
            new PasswordHasher(),
            $this->auditTrail(),
            $this->transaction(),
        );
    }

    public function verifyPhysician(): VerifyPhysician
    {
        return $this->verifyPhysician ??= new VerifyPhysician(
            $this->physicians(),
            $this->auditTrail(),
            $this->transaction(),
        );
    }

    public function relationships(): PatientRelationshipRepository
    {
        return $this->relationships ??= new PdoPatientRelationshipRepository($this->pdo());
    }

    public function appointments(): AppointmentRepository
    {
        return $this->appointments ??= new PdoAppointmentRepository($this->pdo(), $this->transaction());
    }

    public function schedule(): ScheduleRepository
    {
        return $this->schedule ??= new PdoScheduleRepository($this->pdo());
    }

    public function resourceBlocks(): ResourceBlockRepository
    {
        return $this->resourceBlocks ??= new PdoResourceBlockRepository($this->pdo());
    }

    public function resourceAdmin(): ResourceAdminRepository
    {
        return $this->resourceAdmin ??= new PdoResourceAdminRepository($this->pdo());
    }

    public function scheduleBoard(): ScheduleBoard
    {
        return $this->scheduleBoard ??= new ScheduleBoard(
            $this->schedule(),
            $this->resourceBlocks(),
        );
    }

    public function rescheduleAppointment(): RescheduleAppointment
    {
        return $this->rescheduleAppointment ??= new RescheduleAppointment(
            $this->appointments(),
            $this->transaction(),
            $this->outbox(),
        );
    }

    public function cancelAppointment(): CancelAppointment
    {
        return $this->cancelAppointment ??= new CancelAppointment(
            $this->appointments(),
            $this->transaction(),
            $this->outbox(),
        );
    }

    public function scheduleWorkspace(): ScheduleWorkspace
    {
        return new ScheduleWorkspace(
            $this->scheduleBoard(),
            $this->referrals(),
            $this->appointments(),
            $this->bookAppointment(),
            $this->rescheduleAppointment(),
            $this->cancelAppointment(),
        );
    }

    public function bookAppointment(): BookAppointment
    {
        return $this->bookAppointment ??= new BookAppointment(
            $this->referrals(),
            $this->appointments(),
            $this->transaction(),
            $this->outbox(),
        );
    }

    public function procedureMilestones(): ProcedureMilestoneRepository
    {
        return $this->procedureMilestones ??= new PdoProcedureMilestoneRepository($this->pdo());
    }

    public function recordProcedureMilestone(): RecordProcedureMilestone
    {
        // The consent boundary is passed in because "consent verified" has to name
        // the record it verified; without one there is nothing to assert, and the
        // command refuses rather than storing a claim the record cannot support.
        return $this->recordProcedureMilestone ??= new RecordProcedureMilestone(
            $this->appointments(),
            $this->procedureMilestones(),
            $this->consents(),
            new Validator(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function recordPatientArrival(): RecordPatientArrival
    {
        return $this->recordArrival ??= new RecordPatientArrival($this->appointments());
    }

    public function completeProcedureSession(): CompleteProcedureSession
    {
        return $this->completeSession ??= new CompleteProcedureSession($this->appointments());
    }

    public function recordUrgentContactAttempt(): RecordUrgentContactAttempt
    {
        return $this->recordUrgentContact ??= new RecordUrgentContactAttempt($this->urgentCases());
    }

    public function escalateUrgentCase(): EscalateUrgentCase
    {
        return $this->escalateUrgent ??= new EscalateUrgentCase($this->urgentCases());
    }

    public function closeUrgentCase(): CloseUrgentCase
    {
        return $this->closeUrgent ??= new CloseUrgentCase($this->urgentCases());
    }

    public function openUrgentReview(): OpenUrgentReview
    {
        return $this->openReview ??= new OpenUrgentReview($this->urgentCases());
    }

    public function advanceUrgentCoordination(): AdvanceUrgentCoordination
    {
        return $this->advanceCoordination ??= new AdvanceUrgentCoordination($this->urgentCases());
    }

    public function recordUrgentDecision(): RecordUrgentDecision
    {
        return $this->recordUrgentDecision ??= new RecordUrgentDecision(
            $this->urgentCases(),
            new Validator(),
            $this->transaction(),
        );
    }

    public function idempotency(): IdempotencyStore
    {
        return $this->idempotency ??= new PdoIdempotencyStore($this->pdo());
    }

    public function submitReferral(): SubmitElectiveReferral
    {
        return $this->submitReferral ??= new SubmitElectiveReferral(
            $this->referrals(),
            new Validator(),
            $this->idempotency(),
            $this->physicians(),
        );
    }

    public function users(): UserRepository
    {
        return $this->users ??= new PdoUserRepository($this->pdo());
    }

    public function accountRequests(): AccountRequestRepository
    {
        return $this->accountRequests ??= new PdoAccountRequestRepository($this->pdo());
    }

    public function accountRequestAttempts(): AccountRequestAttempts
    {
        return $this->accountRequestAttempts ??= new PdoAccountRequestAttempts($this->pdo());
    }

    public function accountRequestThrottle(): AccountRequestThrottle
    {
        return $this->accountRequestThrottle ??= new AccountRequestThrottle($this->accountRequestAttempts());
    }

    public function requestAccount(): RequestAccount
    {
        return $this->requestAccount ??= new RequestAccount(
            $this->accountRequests(),
            $this->accountRequestThrottle(),
            new SessionHumanCheck(),
            $this->auditTrail(),
        );
    }

    public function approveAccountRequest(): ApproveAccountRequest
    {
        return $this->approveAccountRequest ??= new ApproveAccountRequest(
            $this->accountRequests(),
            $this->createUserAccount(),
            $this->physicians(),
            $this->auditTrail(),
            $this->transaction(),
        );
    }

    public function rejectAccountRequest(): RejectAccountRequest
    {
        return $this->rejectAccountRequest ??= new RejectAccountRequest(
            $this->accountRequests(),
            $this->auditTrail(),
        );
    }

    public function auth(): Auth
    {
        return $this->auth ??= new Auth($this->users(), new PasswordHasher(), $this->config->sessionLifetime());
    }

    public function gate(): Gate
    {
        return $this->gate ??= new Gate($this->auth());
    }

    public function outbox(): OutboxRepository
    {
        return $this->outbox ??= new PdoOutboxRepository($this->pdo());
    }

    public function dispatcher(): OutboxDispatcher
    {
        return $this->dispatcher ??= new OutboxDispatcher($this->outbox(), $this->transport());
    }

    /**
     * Development writes messages to a log; production posts them to the
     * gateway bridge. A provider is never called from a web request.
     */
    public function transport(): NotificationTransport
    {
        $settings = $this->notificationSettings ?? NotificationSettings::fromConfig($this->config);

        // Production is only allowed to claim delivery when something can deliver. A log driver there
        // marks rows `sent` and sends nothing, and the outbox is the record staff use to answer "was the
        // patient told?" — so the answer has to be a failure they can see, not a receipt they cannot.
        $readiness = $settings->readiness();

        if ($settings->production && !$readiness['ok']) {
            return new MisconfiguredTransport((string) $readiness['reason']);
        }

        if ($settings->driver === 'http') {
            return new HttpTransport(
                new CurlHttpClient(),
                $settings->httpUrl,
                $settings->httpToken,
                $settings->httpTimeoutSeconds,
                new DateTimeZone($settings->timezone),
            );
        }

        if ($settings->driver === 'brevo') {
            // Production sending stays off until O-3 section 8 evidence is
            // accepted. Note what an unactivated transport does: it fails
            // loudly per message rather than falling back to the log driver,
            // because a log driver marks the outbox "sent" and would make the
            // queue look healthy while nothing left the building.
            return new BrevoTransport(
                new CurlHttpClient(),
                $settings->brevoApiKey,
                $settings->brevoSender,
                $settings->brevoSenderName,
                BrevoTransport::ENDPOINT,
                10,
                new DateTimeZone($settings->timezone),
                !$settings->production || $settings->approved,
            );
        }

        return new LogTransport(
            $this->config->root('var/logs/notifications.log'),
            new DateTimeZone($settings->timezone),
        );
    }

    public function retentionRepository(): RetentionRepository
    {
        return $this->retentionRepository ??= new PdoRetentionRepository($this->pdo());
    }

    public function retention(): RetentionService
    {
        return new RetentionService(
            $this->retentionRepository(),
            new RetentionPolicy($this->config->retentionDays()),
        );
    }

    /**
     * D-02's per-class retention schedule, and whether it has been activated.
     *
     * Deliberately not consulted by `retention()`: the service still runs the single window, because
     * the schedule is adopted and not activated (see `RetentionSchedule`). `retention:plan` is where
     * the difference is reported, which is the only thing this slice is allowed to change until
     * Legal validates the periods.
     */
    public function retentionSchedule(): RetentionSchedule
    {
        return new RetentionSchedule($this->config->retentionScheduleActive());
    }

    /**
     * The classes one sweep applies to, with the schedule deciding which of them exist.
     *
     * This is the wiring `retention:purge` used to build inline, moved here so the command can be
     * constructed with a fixed set and tested. `$days` overrides the booking class only — the same
     * scope it had as a console flag — because an override on a legal period is a deliberate act by
     * an operator, not something a convenience flag should spread to classes Legal has sized.
     */
    public function sweep(?int $days): RetentionSweepSet
    {
        $schedule = $this->retentionSchedule();
        $active = $schedule->isActive();

        $bookingDays = $days ?? ($active
            ? $schedule->daysFor('appointment_and_administrative')
            : $this->config->retentionDays());

        return new RetentionSweepSet(
            bookings: new RetentionService($this->retentionRepository(), new RetentionPolicy($bookingDays)),
            referrals: $this->referralRetention(),
            notifications: $active ? $this->notificationRetention($schedule->daysFor('notification_and_outbox')) : null,
            dispatchRuns: $active ? $this->dispatchRunRetention($schedule->daysFor('dispatch_runs')) : null,
            uploads: $active
                ? $this->clinicalDocumentRetention($schedule->daysFor('uploaded_clinical_documents'))
                : null,
            security: $active ? $this->securityAuditRetention($schedule->daysFor('security_and_audit')) : null,
            consents: $active ? $this->procedureConsentRetention($schedule->daysFor('clinical_and_procedure')) : null,
        );
    }

    public function referralAccess(): ReferralAccessResolver
    {
        return $this->referralAccess ??= new ReferralAccessResolver(
            new ReferralAccessPolicy(),
            $this->physicians(),
            $this->relationships(),
        );
    }

    public function documentStorage(): DocumentStorage
    {
        return $this->documentStorage ??= new FilesystemDocumentStorage($this->config->documentStoragePath());
    }

    public function documents(): DocumentRepository
    {
        return $this->documents ??= new PdoDocumentRepository($this->pdo(), $this->transaction());
    }

    public function trackingTokens(): TrackingTokenRepository
    {
        return $this->trackingTokens ??= new PdoTrackingTokenRepository($this->pdo());
    }

    public function trackingLink(): ReferralTrackingLink
    {
        return $this->trackingLink ??= new ReferralTrackingLink(
            $this->trackingTokens(),
            $this->referrals(),
            $this->config->trackingLinkTtlMinutes(),
        );
    }

    /**
     * The document screen's collaborators. Built once so the page, the upload,
     * the stream and the review all share one access policy and one storage root.
     */
    public function documentWorkspace(): DocumentWorkspace
    {
        $types = $this->config->documentTypes();
        $access = $this->referralAccess();

        $upload = $this->uploadDocument ??= new UploadReferralDocument(
            $this->documents(),
            $this->documentStorage(),
            new FileSignatureScanner(),
            $access,
            $this->transaction(),
            $types,
            $this->config->documentMaxBytes(),
        );

        $accessService = $this->documentAccess ??= new DocumentAccessService(
            $this->documents(),
            $this->referrals(),
            $access,
        );

        $review = $this->reviewDocument ??= new ReviewQuarantinedDocument(
            $this->documents(),
            $accessService,
            $this->auditTrail(),
            $this->transaction(),
        );

        return new DocumentWorkspace(
            $this->referrals(),
            $this->documents(),
            $this->documentStorage(),
            $access,
            $upload,
            $review,
            $accessService,
            $this->trackingLink(),
            $types,
        );
    }

    public function referralRetention(): ReferralRetentionService
    {
        $repository = $this->referralRetentionRepository ??= new PdoReferralRetentionRepository(
            $this->pdo(),
            $this->transaction(),
        );

        // Referrals carry their own class in D-02's table. Reading it here keeps the schedule the only
        // place a period is decided: today both are seven years, but a rule that is right by coincidence
        // is a rule that will be wrong quietly.
        $schedule = $this->retentionSchedule();
        $days = $schedule->isActive()
            ? $schedule->daysFor('referral_and_intake')
            : $this->config->retentionDays();

        return new ReferralRetentionService(
            $repository,
            $this->documentStorage(),
            new RetentionPolicy($days),
        );
    }

    public function notificationRetention(int $days): NotificationRetentionService
    {
        $repository = $this->notificationRetentionRepository ??= new PdoNotificationRetentionRepository($this->pdo());

        // The days come from the caller, and the caller reads `RetentionSchedule::daysFor()`: this
        // class retires at 365 days, and a policy built from `retentionDays()` would hold it for seven
        // years. Passing the number in keeps one place — the schedule — deciding periods.
        return new NotificationRetentionService($repository, new RetentionPolicy($days));
    }

    public function notificationQueue(): NotificationQueueRepository
    {
        return $this->notificationQueue ??= new PdoNotificationQueueRepository($this->pdo());
    }

    public function clinicalDocumentRetention(int $days): ClinicalDocumentRetentionService
    {
        $repository = $this->clinicalDocumentRetentionRepository
            ??= new PdoClinicalDocumentRetentionRepository($this->pdo());

        // The storage is the same one uploads write to. A sweep that deleted rows and left bytes behind
        // would be the exact failure the ordering inside the service exists to prevent, so it is the same
        // instance, not a second one built from the same path.
        return new ClinicalDocumentRetentionService($repository, $this->documentStorage(), new RetentionPolicy($days));
    }

    public function dispatchRunRetention(int $days): DispatchRunRetentionService
    {
        $repository = $this->dispatchRunRetentionRepository ??= new PdoDispatchRunRetentionRepository($this->pdo());

        // Same rule as the notification class: the period comes from `RetentionSchedule::daysFor()`,
        // never from `retentionDays()`. `dispatch_runs` at 1,825 days and a default window of 2,557
        // would disagree quietly, and the class would be retaining two more years than adopted.
        return new DispatchRunRetentionService($repository, new RetentionPolicy($days));
    }

    public function securityAuditRetention(int $days): SecurityAuditRetentionService
    {
        $repository = $this->securityAuditRetentionRepository
            ??= new PdoSecurityAuditRetentionRepository($this->pdo());

        // The period comes from `RetentionSchedule::daysFor('security_and_audit')`, never from
        // `retentionDays()`. This is the class whose period must stay at least as long as every class it
        // describes, so a silent fallback to a shorter default would be the one substitution here that
        // destroys evidence rather than keeping it too long.
        return new SecurityAuditRetentionService($repository, new RetentionPolicy($days));
    }

    public function procedureConsentRetention(int $days): ProcedureConsentRetentionService
    {
        $repository = $this->procedureConsentRetentionRepository
            ??= new PdoProcedureConsentRetentionRepository($this->pdo());

        // `clinical_and_procedure` is 1,825 days, so the period comes from `daysFor()` and not from
        // `retentionDays()`: falling back to the 2,557-day default would keep consent detail two years
        // past the period Legal adopted, which is the opposite mistake to the security class's.
        return new ProcedureConsentRetentionService($repository, new RetentionPolicy($days));
    }

    public function dispatchRuns(): DispatchRunRepository
    {
        return $this->dispatchRuns ??= new PdoDispatchRunRepository($this->pdo());
    }

    public function restoreDrills(): RestoreDrillRepository
    {
        return $this->restoreDrills ??= new PdoRestoreDrillRepository($this->pdo());
    }

    public function operationalAppointments(): OperationalAppointmentRepository
    {
        return $this->operationalAppointments ??= new PdoOperationalAppointmentRepository($this->pdo());
    }

    /**
     * Saves one appointment, validates it against the enum, and writes the audit row in the same
     * transaction. Constructed per call rather than memoised: it holds nothing but references, and a
     * cached instance would hide a change to the audit trail binding during a test.
     */
    public function saveOperationalAppointment(): SaveOperationalAppointment
    {
        return new SaveOperationalAppointment(
            $this->operationalAppointments(),
            new Validator(),
            $this->transaction(),
            $this->auditTrail(),
        );
    }

    public function audit(): AuditRepository
    {
        return new PdoAuditRepository($this->pdo());
    }

    /**
     * The append-only trail for authority, credential and document decisions.
     *
     * One per process: PHP serves one request per process here, and a console
     * invocation is one run, so a per-process id is a faithful correlation id
     * without threading a value through every command signature.
     */
    public function auditTrail(): AuditTrail
    {
        return $this->auditTrail ??= new PdoAuditTrail($this->pdo(), $this->requestId());
    }

    /** Correlation id for this request or console run, generated once. */
    public function requestId(): string
    {
        return $this->requestId ??= bin2hex(random_bytes(8));
    }

    public function logReader(): LogReader
    {
        return $this->logReader ??= new LogReader($this->config->logDirectory());
    }

    public function migrator(): Migrator
    {
        return $this->migrator ??= new Migrator($this->pdo(), $this->root('database/migrations'));
    }

    public function backups(): DatabaseBackup
    {
        return $this->backups ??= new DatabaseBackup(
            $this->pdo(),
            $this->config->database()['database'],
            $this->config->backupDirectory(),
            function (string $database): PDO {
                $configuration = $this->config->database();
                $configuration['database'] = $database;

                return Connection::create($configuration, $database === '');
            },
            $this->config->backupEncryptionKey(),
        );
    }

    public function diagnostics(): Diagnostics
    {
        return $this->diagnostics ??= new Diagnostics(
            $this->pdo(),
            $this->migrator(),
            $this->backups(),
            $this->logReader(),
            $this->root(),
        );
    }

    public function calendar(): ClinicCalendar
    {
        return $this->calendar ??= new PdoClinicCalendar($this->pdo());
    }

    public function bookings(): BookingService
    {
        return new BookingService(
            // The application's unit of work, not a second one: a booking write can then join a
            // caller's transaction instead of opening one MySQL would refuse.
            new PdoBookingRepository($this->pdo(), $this->transaction()),
            new Validator(),
            new DateTimeZone($this->config->timezone()),
            $this->calendar(),
        );
    }

    /**
     * The composition root is the factory, rather than a closure built per route.
     *
     * The controllers ask for a `BookingServiceFactory`; this is the only class that can build
     * one, because it owns the connection and the unit of work. Delegating keeps the decision in
     * one place and makes the route table read as "this controller, with the application's
     * services" instead of a dozen one-line closures whose return types nothing checked.
     */
    public function bookingService(): BookingService
    {
        return $this->bookings();
    }

    private function kernel(): Kernel
    {
        return $this->kernel ??= new Kernel(
            $this->router,
            $this->view,
            $this->logger,
            $this->root('templates'),
            $this->config->debug(),
            $this->requestId(),
        );
    }
}
