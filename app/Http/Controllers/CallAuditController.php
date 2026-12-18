<?php

namespace App\Http\Controllers;

use App\Models\EnreachCallAudit;
use App\Models\Dealership;
use App\Models\User;
use App\Models\Zone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;

class CallAuditController extends Controller
{
    private const PERMISSION = 'call-audits.view';

    private const RECORDING_URL_PREFIX = 'https://manager.masvoz.es/api/rs/call/detail/download/iframe/uniqueid/';

    private const SORTABLE_COLUMNS = [
        'audit_date' => 'Fecha de auditoría',
        'call_puid' => 'PUID',
        'score' => 'Nota provisional',
        'coverage' => 'Cobertura',
    ];

    private const SCORE_FILTERS = [
        'with_score',
        'without_score',
        'passed',
        'failed',
    ];

    private const CALL_TYPE_FILTERS = [
        'Venta',
        'Venta con cambio',
        'Tasación',
        'Financiación',
        'Garantía',
        'Postventa',
        'Seguimiento',
        'Otro',
        'Sin clasificar',
    ];

    private const USER_TYPE_COMMERCIALS = 'commercials';

    private const USER_TYPE_CALL_CENTER = 'call_center';

    private const USER_TYPE_ALL = 'all';

    private const USER_TYPE_FILTERS = [
        self::USER_TYPE_COMMERCIALS,
        self::USER_TYPE_CALL_CENTER,
        self::USER_TYPE_ALL,
    ];

    private const RANKING_SORTABLE_COLUMNS = [
        'delegation' => 'Delegación',
        'zone' => 'Zona',
        'score' => 'Nota media',
        'audits' => 'Auditorías',
        'coverage' => 'Cobertura media',
        'critical' => 'Críticos',
    ];

    public function index(Request $request): View|JsonResponse
    {
        $this->authorize($request);

        $requestedSort = (string) $request->query('sort', '');
        $requestedDirection = strtolower((string) $request->query('direction', ''));
        $sort = $requestedSort ?: 'audit_date';
        $direction = $requestedDirection ?: 'desc';
        $explicitSort = array_key_exists($requestedSort, self::SORTABLE_COLUMNS)
            && in_array($requestedDirection, ['asc', 'desc'], true);

        if (! array_key_exists($sort, self::SORTABLE_COLUMNS)) {
            $sort = 'audit_date';
        }

        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'desc';
        }

        $zoneOptions = Zone::query()->orderBy('name')->pluck('name', 'id')->all();
        $requestedZone = (string) $request->query('zone_id', '');
        $zoneId = ctype_digit($requestedZone) && array_key_exists((int) $requestedZone, $zoneOptions)
            ? (int) $requestedZone
            : null;
        $zoneSalesforceIds = $zoneId !== null ? $this->salesforceIdsForZone($zoneId) : null;
        $commercialOptions = $this->commercialOptions($zoneSalesforceIds);
        $commercial = trim((string) $request->query('commercial', ''));
        $commercial = array_key_exists($commercial, $commercialOptions) ? $commercial : null;
        $dateFrom = $this->validDate($request->query('date_from'));
        $dateTo = $this->validDate($request->query('date_to'));
        $puid = trim((string) $request->query('puid', ''));
        $puid = $puid !== '' ? $puid : null;
        $requiresListeningFilter = $request->boolean('requires_listening');
        $scoreFilter = (string) $request->query('score_filter', '');
        $scoreFilter = in_array($scoreFilter, self::SCORE_FILTERS, true) ? $scoreFilter : null;
        $callType = (string) $request->query('call_type', '');
        $callType = in_array($callType, self::CALL_TYPE_FILTERS, true) ? $callType : null;
        $requestedUserType = (string) $request->query('user_type', '');
        $userType = in_array($requestedUserType, self::USER_TYPE_FILTERS, true)
            ? $requestedUserType
            : self::USER_TYPE_ALL;

        $query = $this->baseAuditQuery($userType)
            ->select([
                'enreach_call_audits.id',
                'enreach_call_audits.audit_result',
                'enreach_call_audits.score',
                'enreach_call_audits.created_at',
                'enreach_call_transcriptions.call_puid',
            ]);

        if ($zoneSalesforceIds !== null) {
            if ($zoneSalesforceIds->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn(
                    DB::raw($this->employeeIdExpression($query->getConnection()->getDriverName())),
                    $zoneSalesforceIds->all(),
                );
            }
        }

        if ($commercial !== null) {
            $query->whereRaw(
                $this->employeeIdExpression($query->getConnection()->getDriverName()) . ' = ?',
                [$commercial],
            );
        }

        if ($requiresListeningFilter) {
            $query->whereRaw('(' . $this->requiresListeningExpression($query->getConnection()->getDriverName()) . ') IS TRUE');
        }

        if ($dateFrom !== null) {
            $query->where('enreach_call_audits.created_at', '>=', $this->auditDateBounds($dateFrom, $dateFrom)[0]);
        }

        if ($dateTo !== null) {
            $query->where('enreach_call_audits.created_at', '<', $this->auditDateBounds($dateTo, $dateTo)[1]);
        }

        if ($puid !== null) {
            $query->where('enreach_call_transcriptions.call_puid', 'like', '%' . $puid . '%');
        }

        if ($callType !== null) {
            $query->whereRaw(
                $this->callTypeExpression($query->getConnection()->getDriverName()) . ' = ?',
                [$callType],
            );
        }

        match ($scoreFilter) {
            'with_score' => $query->whereNotNull('enreach_call_audits.score'),
            'without_score' => $query->whereNull('enreach_call_audits.score'),
            'passed' => $query->whereNotNull('enreach_call_audits.score')->where('enreach_call_audits.score', '>=', 5),
            'failed' => $query->whereNotNull('enreach_call_audits.score')->where('enreach_call_audits.score', '<', 5),
            default => null,
        };

        $sortExpression = match ($sort) {
            'call_puid' => 'enreach_call_transcriptions.call_puid',
            'score' => 'enreach_call_audits.score',
            'coverage' => $this->coverageSortExpression($query->getConnection()->getDriverName()),
            default => 'enreach_call_audits.created_at',
        };

        // Keep NULL values at the end in both directions. Every expression is
        // selected from the closed whitelist above; no request value reaches SQL.
        $query
            ->orderByRaw("CASE WHEN {$sortExpression} IS NULL THEN 1 ELSE 0 END ASC")
            ->orderByRaw("{$sortExpression} " . strtoupper($direction));

        $audits = $query
            ->paginate(15)
            ->withQueryString();

        $commercialUsers = $this->commercialUsersFor($audits->getCollection());

        $viewData = [
            'audits' => $audits,
            'commercialUsers' => $commercialUsers,
            'commercialOptions' => $commercialOptions,
            'zoneOptions' => $zoneOptions,
            'callTypeOptions' => self::CALL_TYPE_FILTERS,
            'userType' => $userType,
            'userTypeOptions' => $this->userTypeOptions(),
            'selectedCommercialLabel' => $commercial !== null
                ? ($commercialOptions[$commercial]['label'] ?? '')
                : '',
            'filters' => [
                'zone_id' => $zoneId,
                'commercial' => $commercial,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'puid' => $puid,
                'requires_listening' => $requiresListeningFilter,
                'score_filter' => $scoreFilter,
                'call_type' => $callType,
                'user_type' => in_array($requestedUserType, self::USER_TYPE_FILTERS, true) ? $requestedUserType : null,
            ],
            'filterQuery' => array_filter([
                'zone_id' => $zoneId,
                'commercial' => $commercial,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'puid' => $puid,
                'requires_listening' => $requiresListeningFilter ? '1' : null,
                'score_filter' => $scoreFilter,
                'call_type' => $callType,
                'user_type' => in_array($requestedUserType, self::USER_TYPE_FILTERS, true) ? $requestedUserType : null,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            'sort' => $sort,
            'direction' => $direction,
            'explicitSort' => $explicitSort,
            'sortableColumns' => self::SORTABLE_COLUMNS,
        ];

        if ($request->boolean('ajax')) {
            return response()->json([
                'html' => view('call-audits.index', $viewData)->render(),
                'total' => $audits->total(),
            ]);
        }

        return view('call-audits.index', $viewData);
    }

    public function dashboard(Request $request): View|JsonResponse
    {
        $this->authorize($request);

        $userType = (string) $request->query('user_type', self::USER_TYPE_COMMERCIALS);
        $userType = in_array($userType, self::USER_TYPE_FILTERS, true)
            ? $userType
            : self::USER_TYPE_COMMERCIALS;
        $showTerritorialComparisons = $userType !== self::USER_TYPE_CALL_CENTER;

        [$dateFrom, $dateTo] = $this->dashboardDateRange($request);
        $dateBounds = $this->auditDateBounds($dateFrom, $dateTo);
        $query = $this->baseAuditQuery($userType)
            ->where('enreach_call_audits.created_at', '>=', $dateBounds[0])
            ->where('enreach_call_audits.created_at', '<', $dateBounds[1]);
        $zoneOptions = Zone::query()->orderBy('name')->pluck('name', 'id')->all();
        $requestedZone = (string) $request->query('zone_id', '');
        $zoneId = ctype_digit($requestedZone) && array_key_exists((int) $requestedZone, $zoneOptions)
            ? (int) $requestedZone
            : null;
        $rankingSort = (string) $request->query('ranking_sort', 'score');
        $rankingSort = array_key_exists($rankingSort, self::RANKING_SORTABLE_COLUMNS) ? $rankingSort : 'score';
        $rankingDirection = strtolower((string) $request->query('ranking_direction', 'desc'));
        $rankingDirection = in_array($rankingDirection, ['asc', 'desc'], true) ? $rankingDirection : 'desc';
        $rankingExpanded = $request->boolean('ranking_expanded');

        if ($zoneId !== null) {
            $zoneSalesforceIds = $this->salesforceIdsForZone($zoneId);

            if ($zoneSalesforceIds->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn(
                    DB::raw($this->employeeIdExpression($query->getConnection()->getDriverName())),
                    $zoneSalesforceIds->all(),
                );
            }
        }

        $driver = $query->getConnection()->getDriverName();
        $coverageExpression = $this->coverageSortExpression($driver);
        $requiresListeningExpression = $this->requiresListeningExpression($driver);
        $callTypeDistribution = $this->callTypeDistribution(clone $query);
        $summary = $query
            ->selectRaw('AVG(enreach_call_audits.score) as average_score')
            ->selectRaw('COUNT(enreach_call_audits.score) as computable_count')
            ->selectRaw("AVG({$coverageExpression}) as average_coverage")
            ->selectRaw("COUNT(CASE WHEN {$requiresListeningExpression} THEN 1 END) as critical_count")
            ->first();

        $viewData = [
            'zoneOptions' => $zoneOptions,
            'selectedZoneId' => $zoneId,
            'zoneQuery' => array_filter([
                'zone_id' => $zoneId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'user_type' => $userType,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            'userType' => $userType,
            'userTypeOptions' => $this->userTypeOptions(),
            'showTerritorialComparisons' => $showTerritorialComparisons,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'dateMax' => CarbonImmutable::now(config('app.timezone', 'UTC'))->toDateString(),
            'defaultDateFrom' => CarbonImmutable::now(config('app.timezone', 'UTC'))->startOfDay()->subDays(29)->toDateString(),
            'defaultDateTo' => CarbonImmutable::now(config('app.timezone', 'UTC'))->toDateString(),
            'territorialRows' => $showTerritorialComparisons
                ? $this->territorialComparison($zoneOptions, $dateBounds, $userType)
                : [],
            'callTypeDistribution' => $callTypeDistribution,
            'scoreEvolution' => $this->scoreEvolution($zoneOptions, $zoneId, $userType),
            'criteriaCompliance' => $this->criteriaCompliance($zoneId, $dateBounds, $userType),
            'criteriaMatrix' => $showTerritorialComparisons
                ? $this->criteriaComplianceMatrix($zoneOptions, $dateBounds, $userType)
                : ['version' => null, 'excluded_audit_count' => 0, 'blocks' => []],
            'delegationRankingRows' => $showTerritorialComparisons
                ? $this->delegationRanking($zoneOptions, $zoneId, $rankingSort, $rankingDirection, $dateBounds, $userType)
                : [],
            'delegationRankingSort' => $rankingSort,
            'delegationRankingDirection' => $rankingDirection,
            'delegationRankingExpanded' => $rankingExpanded,
            'averageScoreValue' => $summary?->average_score !== null ? (float) $summary->average_score : null,
            'averageScore' => $summary?->average_score !== null
                ? number_format((float) $summary->average_score, 1, ',', '.')
                : '—',
            'computableCount' => (int) ($summary?->computable_count ?? 0),
            'averageCoverageValue' => $summary?->average_coverage !== null ? (float) $summary->average_coverage : null,
            'averageCoverage' => $summary?->average_coverage !== null
                ? number_format((float) $summary->average_coverage, 1, ',', '.') . '%'
                : '—',
            'criticalCount' => (int) ($summary?->critical_count ?? 0),
        ];

        if ($request->boolean('ajax')) {
            return response()->json([
                'html' => view('call-audits.partials.dashboard-summary', $viewData)->render(),
            ]);
        }

        return view('call-audits.dashboard', $viewData);
    }

    public function show(Request $request, int $audit): View
    {
        $this->authorize($request);

        $auditRecord = EnreachCallAudit::query()
            ->with('transcription')
            ->whereKey($audit)
            ->whereHas('transcription', fn ($query) => $query->where('audited_by_ai', true))
            ->firstOrFail();

        $commercialUser = $this->commercialUsersFor(collect([$auditRecord]))[$auditRecord->employeeId() ?? ''] ?? null;

        return view('call-audits.show', [
            'audit' => $auditRecord,
            'commercialName' => $commercialUser?->name ?? 'Comercial sin identificar',
        ]);
    }

    public function recording(Request $request, int $audit): HttpResponse|JsonResponse|StreamedResponse
    {
        $this->authorize($request);

        $auditRecord = EnreachCallAudit::query()
            ->with('transcription')
            ->whereKey($audit)
            ->whereHas('transcription', fn ($query) => $query->where('audited_by_ai', true))
            ->firstOrFail();

        $puid = trim((string) ($auditRecord->transcription?->call_puid ?? ''));

        if ($puid === '') {
            return $this->recordingError($request, 'La grabación no está disponible porque la llamada no tiene PUID.', 404);
        }

        if (preg_match('~[\x00-\x20\x7F\\/]~', $puid) === 1 || strlen($puid) > 512) {
            return $this->recordingError($request, 'La grabación no está disponible para este identificador.', 404);
        }

        $username = config('services.enreach_recordings.username');
        $password = config('services.enreach_recordings.password');

        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            return $this->recordingError($request, 'La reproducción de grabaciones no está configurada en el servidor.', 503);
        }

        $range = $request->header('Range');
        $requestHeaders = [];

        if ($range !== null) {
            if (! is_string($range) || preg_match('/^bytes=\d*-\d*$/', trim($range)) !== 1) {
                return $this->recordingError($request, 'El rango de reproducción solicitado no es válido.', 416, ['Content-Range' => 'bytes */*']);
            }

            $requestHeaders['Range'] = trim($range);
        }

        $url = self::RECORDING_URL_PREFIX . rawurlencode($puid) . '.mp3';

        try {
            $upstream = Http::withBasicAuth($username, $password)
                ->withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                ])
                ->timeout(60)
                ->connectTimeout(10)
                ->withHeaders($requestHeaders)
                ->get($url);
        } catch (ConnectionException) {
            Log::warning('Enreach recording connection failed.', ['audit_id' => $audit]);

            return $this->recordingError($request, 'No se ha podido conectar con el proveedor de grabaciones.', 502);
        }

        Log::info('Enreach recording response received.', [
            'audit_id' => $audit,
            'status' => $upstream->status(),
            'content_type' => $upstream->header('Content-Type'),
            'content_length' => $upstream->header('Content-Length'),
            'content_range' => $upstream->header('Content-Range'),
            'requested_range' => $range,
        ]);

        if ($upstream->status() === 401 || $upstream->status() === 403) {
            return $this->recordingError($request, 'El proveedor no ha autorizado el acceso a esta grabación.', 502);
        }

        if ($upstream->status() === 404) {
            return $this->recordingError($request, 'El proveedor no tiene disponible la grabación de esta llamada.', 404);
        }

        if ($upstream->status() === 416) {
            return $this->recordingError($request, 'El proveedor no admite el tramo solicitado de la grabación.', 416, [
                'Content-Range' => $upstream->header('Content-Range') ?: 'bytes */*',
            ]);
        }

        if ($upstream->status() < 200 || $upstream->status() > 299) {
            return $this->recordingError($request, 'No se ha podido obtener la grabación en este momento.', 502);
        }

        $resource = $upstream->resource();

        if (! is_resource($resource)) {
            return $this->recordingError($request, 'No se ha podido reproducir la grabación recibida.', 502);
        }

        $initialChunk = fread($resource, 8192);

        if ($initialChunk === false || $initialChunk === '') {
            fclose($resource);
            Log::warning('Enreach recording response contained no audio bytes.', ['audit_id' => $audit]);

            return $this->recordingError($request, 'El proveedor no ha devuelto datos de audio reproducibles.', 502);
        }

        Log::info('Enreach recording audio bytes received.', [
            'audit_id' => $audit,
            'bytes' => strlen($initialChunk),
        ]);

        $responseHeaders = [
            'Content-Type' => $upstream->header('Content-Type') ?: 'audio/mpeg',
            'Cache-Control' => 'private, no-store',
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
        ];

        foreach (['Content-Length', 'Content-Range'] as $header) {
            $value = $upstream->header($header);

            if (is_string($value) && $value !== '') {
                $responseHeaders[$header] = $value;
            }
        }

        if ($request->boolean('download')) {
            $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $puid) ?: 'grabacion';
            $responseHeaders['Content-Disposition'] = 'attachment; filename="llamada-' . $filename . '.mp3"';
        }

        return response()->stream(function () use ($resource, $initialChunk): void {
            try {
                echo $initialChunk;
                flush();

                while (! feof($resource)) {
                    $chunk = fread($resource, 8192);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                    flush();
                }
            } finally {
                fclose($resource);
            }
        }, $upstream->status(), $responseHeaders);
    }

    private function recordingError(Request $request, string $message, int $status, array $headers = []): HttpResponse|JsonResponse
    {
        $responseHeaders = array_merge([
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'text/plain; charset=UTF-8',
        ], $headers);

        if ($request->boolean('diagnostic') || $request->expectsJson()) {
            return response()->json(['message' => $message], $status, $responseHeaders);
        }

        return response($message, $status, $responseHeaders);
    }

    public function destroy(Request $request, int $audit): RedirectResponse
    {
        abort_unless(app_user_has_admin_permission($request->user(), 'call-audits.delete'), 403);

        $auditRecord = EnreachCallAudit::query()
            ->with('transcription')
            ->whereKey($audit)
            ->whereHas('transcription', fn ($query) => $query->where('audited_by_ai', true))
            ->firstOrFail();

        $transcription = $auditRecord->transcription;
        $auditRecord->getConnection()->transaction(function () use ($auditRecord, $transcription): void {
            $auditRecord->delete();
            $transcription?->delete();
        });

        return to_route('call-audits.index')->with('success', 'La auditoría IA y su transcripción se han eliminado definitivamente.');
    }

    private function authorize(Request $request): void
    {
        abort_unless(app_user_has_admin_permission($request->user(), self::PERMISSION), 403);
    }

    private function baseAuditQuery(?string $userType = null)
    {
        $query = EnreachCallAudit::query()
            ->join('enreach_call_transcriptions', 'enreach_call_transcriptions.id', '=', 'enreach_call_audits.transcription_id')
            ->where('enreach_call_transcriptions.audited_by_ai', true);

        if ($userType !== null && $userType !== self::USER_TYPE_ALL) {
            $salesforceIds = $this->salesforceIdsForUserType($userType);
            $employeeExpression = $this->employeeIdExpression($query->getConnection()->getDriverName());

            if ($userType === self::USER_TYPE_CALL_CENTER) {
                if ($salesforceIds->isEmpty()) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn(DB::raw($employeeExpression), $salesforceIds->all());
                }
            } else {
                // The commercial view also includes calls whose Salesforce
                // employee cannot be resolved (historical/unattributed data).
                // Only calls explicitly attributed to Call Center are excluded.
                $callCenterIds = $this->salesforceIdsForUserType(self::USER_TYPE_CALL_CENTER);

                if ($callCenterIds->isNotEmpty()) {
                    $query->where(function ($scope) use ($employeeExpression, $callCenterIds): void {
                        $scope
                            ->whereNull(DB::raw($employeeExpression))
                            ->orWhereNotIn(DB::raw($employeeExpression), $callCenterIds->all());
                    });
                }
            }
        }

        return $query;
    }

    private function salesforceIdsForUserType(string $userType): Collection
    {
        $extraRoles = match ($userType) {
            self::USER_TYPE_COMMERCIALS => [User::ROLE_COMMERCIAL, User::ROLE_STORE_MANAGER],
            self::USER_TYPE_CALL_CENTER => [User::ROLE_CALL_CENTER],
            default => [],
        };

        if ($extraRoles === []) {
            return collect();
        }

        return User::query()
            ->where('role', User::ROLE_USER)
            ->where(function ($roleQuery) use ($extraRoles): void {
                $roleQuery->whereIn('extra_role', $extraRoles)
                    ->orWhereHas('functionalRoles', fn ($query) => $query->whereIn('role_key', $extraRoles));
            })
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->pluck('salesforce_user_id')
            ->map(fn (mixed $id): string => trim((string) $id))
            ->filter()
            ->unique()
            ->values();
    }

    private function userTypeOptions(): array
    {
        return [
            self::USER_TYPE_COMMERCIALS => 'Comerciales',
            self::USER_TYPE_CALL_CENTER => 'Call Center',
            self::USER_TYPE_ALL => 'Toda la empresa',
        ];
    }

    private function callTypeDistribution($scope): array
    {
        $motivoExpression = $this->callTypeExpression($scope->getConnection()->getDriverName());
        $counts = $scope
            ->selectRaw("{$motivoExpression} as motivo")
            ->selectRaw('COUNT(DISTINCT enreach_call_transcriptions.id) as call_count')
            ->groupBy(DB::raw($motivoExpression))
            ->get()
            ->keyBy('motivo');
        $total = $counts->sum(fn (object $row): int => (int) $row->call_count);

        return collect(self::CALL_TYPE_FILTERS)
            ->map(function (string $motivo) use ($counts, $total): array {
                $count = (int) ($counts->get($motivo)?->call_count ?? 0);

                return [
                    'label' => $motivo,
                    'count' => $count,
                    'percentage' => $total > 0 ? ($count / $total) * 100 : 0.0,
                ];
            })
            ->filter(fn (array $row): bool => $row['count'] > 0)
            ->values()
            ->all();
    }

    private function callTypeExpression(string $driver): string
    {
        $rawMotivoExpression = $driver === 'pgsql'
            ? "NULLIF(BTRIM(enreach_call_transcriptions.transcript_raw #>> '{_hrmotor_classification,motivo}'), '')"
            : "NULLIF(TRIM(json_extract(enreach_call_transcriptions.transcript_raw, '$._hrmotor_classification.motivo')), '')";

        return "CASE
            WHEN {$rawMotivoExpression} IN ('Venta', 'Venta con cambio', 'Tasación', 'Financiación', 'Garantía', 'Postventa', 'Seguimiento', 'Otro') THEN {$rawMotivoExpression}
            WHEN {$rawMotivoExpression} IS NULL THEN 'Sin clasificar'
            ELSE 'Otro'
        END";
    }

    private function territorialComparison(array $zoneOptions, array $dateBounds, ?string $userType = null): array
    {
        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereNotNull('dealership_id')
            ->whereHas('assignedDealership')
            ->with('assignedDealership:id,zone_id')
            ->get(['id', 'salesforce_user_id', 'dealership_id']);

        $employeeZones = [];

        foreach ($users as $user) {
            $zoneId = $user->assignedDealership?->zone_id;
            $employeeId = trim((string) $user->salesforce_user_id);

            if ($zoneId === null || $employeeId === '' || ! array_key_exists((int) $zoneId, $zoneOptions)) {
                continue;
            }

            $employeeZones[$employeeId][(int) $zoneId] = true;
        }

        $employeeToZone = collect($employeeZones)
            ->filter(fn (array $zones): bool => count($zones) === 1)
            ->map(fn (array $zones): int => (int) array_key_first($zones));

        $statsByZone = [];
        $employeeIds = $employeeToZone->keys()->all();

        if ($employeeIds !== []) {
            $query = $this->baseAuditQuery($userType);
            $query
                ->where('enreach_call_audits.created_at', '>=', $dateBounds[0])
                ->where('enreach_call_audits.created_at', '<', $dateBounds[1]);
            $employeeExpression = $this->employeeIdExpression($query->getConnection()->getDriverName());
            $stats = $query
                ->whereNotNull('enreach_call_audits.score')
                ->whereIn(DB::raw($employeeExpression), $employeeIds)
                ->selectRaw($employeeExpression . ' as employee_id')
                    ->selectRaw('SUM(enreach_call_audits.score) as score_sum')
                ->selectRaw('COUNT(enreach_call_audits.score) as audit_count')
                ->groupBy(DB::raw($employeeExpression))
                ->get();

            foreach ($stats as $stat) {
                $employeeId = (string) $stat->employee_id;
                $zoneId = $employeeToZone->get($employeeId);

                if ($zoneId === null) {
                    continue;
                }

                $statsByZone[$zoneId] ??= [
                    'score_sum' => 0.0,
                    'audit_count' => 0,
                ];
                $statsByZone[$zoneId]['score_sum'] += (float) ($stat->score_sum ?? 0);
                $statsByZone[$zoneId]['audit_count'] += (int) $stat->audit_count;
            }
        }

        $rows = collect($zoneOptions)
            ->map(function (string $name, int|string $zoneId) use ($statsByZone): array {
                $stats = $statsByZone[(int) $zoneId] ?? null;

                return [
                    'id' => (int) $zoneId,
                    'name' => $name,
                    'average_score' => ($stats !== null && $stats['audit_count'] > 0)
                        ? $stats['score_sum'] / $stats['audit_count']
                        : null,
                    'audit_count' => $stats['audit_count'] ?? 0,
                ];
            })
            ->values()
            ->all();

        usort($rows, function (array $left, array $right): int {
            $leftScore = $left['average_score'];
            $rightScore = $right['average_score'];

            if ($leftScore === null && $rightScore !== null) {
                return 1;
            }

            if ($leftScore !== null && $rightScore === null) {
                return -1;
            }

            if ($leftScore !== null && $rightScore !== null && $leftScore !== $rightScore) {
                return $rightScore <=> $leftScore;
            }

            return strcasecmp($left['name'], $right['name']);
        });

        return $rows;
    }

    private function scoreEvolution(array $zoneOptions, ?int $selectedZoneId, ?string $userType = null): array
    {
        $displayTimezone = config('app.timezone', 'UTC');
        $storageTimezone = config('database.connections.enreach_ai.timezone', 'UTC');
        $now = CarbonImmutable::now($displayTimezone);
        $currentMonth = $now->startOfMonth();
        $months = [];
        $monthNames = [
            1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun',
            7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic',
        ];

        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $currentMonth->subMonths($offset);
            $months[] = [
                'key' => $month->format('Y-m'),
                'label' => $monthNames[(int) $month->format('n')] . ' ' . $month->format('Y'),
                'in_progress' => $month->isSameMonth($currentMonth),
            ];
        }

        $monthFrom = $currentMonth->subMonths(5)->toDateString();
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $monthFrom, $displayTimezone)
            ->startOfDay()
            ->setTimezone($storageTimezone);
        // Include all recordings created today; the dashboard date filters
        // are day-based and must not drop an audit created a moment later.
        $until = $now->endOfDay()->setTimezone($storageTimezone);
        $dateBounds = [$from->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s')];
        $monthKeys = array_fill_keys(array_column($months, 'key'), true);

        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereNotNull('dealership_id')
            ->whereHas('assignedDealership')
            ->with('assignedDealership:id,zone_id')
            ->get(['id', 'salesforce_user_id', 'dealership_id']);

        $employeeZones = [];

        foreach ($users as $user) {
            $employeeId = trim((string) $user->salesforce_user_id);
            $zoneId = $user->assignedDealership?->zone_id;

            if ($employeeId === '' || $zoneId === null || ! array_key_exists((int) $zoneId, $zoneOptions)) {
                continue;
            }

            $employeeZones[$employeeId][(int) $zoneId] = true;
        }

        $employeeToZone = collect($employeeZones)
            ->filter(fn (array $zones): bool => count($zones) === 1)
            ->map(fn (array $zones): int => (int) array_key_first($zones));
        $statsByMonth = [];

        $query = $this->baseAuditQuery($userType)
            ->where('enreach_call_audits.created_at', '>=', $dateBounds[0])
            ->where('enreach_call_audits.created_at', '<', $dateBounds[1]);
        $driver = $query->getConnection()->getDriverName();
        $employeeExpression = $this->employeeIdExpression($driver);
        $monthExpression = $driver === 'pgsql'
            ? "to_char(date_trunc('month', (enreach_call_audits.created_at AT TIME ZONE '" . str_replace("'", "''", $storageTimezone) . "') AT TIME ZONE '" . str_replace("'", "''", $displayTimezone) . "'), 'YYYY-MM')"
            : "strftime('%Y-%m', enreach_call_audits.created_at)";

        // The national series deliberately has no employee/zona restriction:
        // unresolved territorial attribution must not turn a numeric score into
        // a missing national value. The same aggregate also feeds resolved
        // zone points below, avoiding one query per month or per zone.
        $stats = $query
            ->whereNotNull('enreach_call_audits.score')
            ->selectRaw($monthExpression . ' as month_key')
            ->selectRaw($employeeExpression . ' as employee_id')
            ->selectRaw('SUM(enreach_call_audits.score) as score_sum')
            ->selectRaw('COUNT(enreach_call_audits.score) as audit_count')
            ->groupByRaw($monthExpression)
            ->groupBy(DB::raw($employeeExpression))
            ->get();

        foreach ($stats as $stat) {
            $monthKey = (string) $stat->month_key;
            $employeeId = trim((string) ($stat->employee_id ?? ''));

            if (! isset($monthKeys[$monthKey])) {
                continue;
            }

            $scoreSum = (float) ($stat->score_sum ?? 0);
            $auditCount = (int) $stat->audit_count;
            $statsByMonth[$monthKey]['national_sum'] = ($statsByMonth[$monthKey]['national_sum'] ?? 0.0) + $scoreSum;
            $statsByMonth[$monthKey]['national_count'] = ($statsByMonth[$monthKey]['national_count'] ?? 0) + $auditCount;

            $zoneId = $employeeToZone->get($employeeId);

            if ($zoneId === null) {
                continue;
            }

            $statsByMonth[$monthKey]['zones'][$zoneId]['sum'] = ($statsByMonth[$monthKey]['zones'][$zoneId]['sum'] ?? 0.0) + $scoreSum;
            $statsByMonth[$monthKey]['zones'][$zoneId]['count'] = ($statsByMonth[$monthKey]['zones'][$zoneId]['count'] ?? 0) + $auditCount;
        }

        $valuesFor = function (callable $getter) use ($months, $statsByMonth): array {
            return array_map(function (array $month) use ($getter, $statsByMonth): array {
                return $getter($statsByMonth[$month['key']] ?? null);
            }, $months);
        };

        $nationalValues = $valuesFor(function (?array $stats): array {
            $count = (int) (is_array($stats) ? ($stats['national_count'] ?? 0) : 0);

            return [
                'value' => $count > 0 ? (float) $stats['national_sum'] / $count : null,
                'count' => $count,
            ];
        });
        $selectedZoneName = $selectedZoneId !== null ? ($zoneOptions[$selectedZoneId] ?? null) : null;
        $selectedValues = $selectedZoneId !== null
            ? $valuesFor(function (?array $stats) use ($selectedZoneId): array {
                $zoneStats = is_array($stats) ? ($stats['zones'][$selectedZoneId] ?? null) : null;
                $count = (int) ($zoneStats['count'] ?? 0);

                return [
                    'value' => $count > 0 ? (float) $zoneStats['sum'] / $count : null,
                    'count' => $count,
                ];
            })
            : null;

        return [
            'months' => $months,
            'national_label' => count($zoneOptions) === Zone::query()->count()
                ? 'Media nacional'
                : 'Media del ámbito visible',
            'selected_zone_name' => $selectedZoneName,
            'target' => array_map(fn (array $month): array => ['value' => 8.5, 'count' => null], $months),
            'national' => $nationalValues,
            'selected_zone' => $selectedValues,
        ];
    }

    /**
     * Aggregates the criterion evaluations without applying the global score
     * filter. The PostgreSQL path expands and aggregates JSONB in the server;
     * the SQLite branch is only a compatibility fallback for the test suite.
     */
    private function criteriaCompliance(?int $zoneId, array $dateBounds, ?string $userType = null): array
    {
        $scope = $this->baseAuditQuery($userType)
            ->where('enreach_call_audits.created_at', '>=', $dateBounds[0])
            ->where('enreach_call_audits.created_at', '<', $dateBounds[1]);

        if ($zoneId !== null) {
            $zoneSalesforceIds = $this->salesforceIdsForZone($zoneId);

            if ($zoneSalesforceIds->isEmpty()) {
                return [
                    'version' => null,
                    'excluded_audit_count' => 0,
                    'blocks' => [],
                ];
            }

            $scope->whereIn(
                DB::raw($this->employeeIdExpression($scope->getConnection()->getDriverName())),
                $zoneSalesforceIds->all(),
            );
        }

        $driver = $scope->getConnection()->getDriverName();
        $versionExpression = $driver === 'pgsql'
            ? "COALESCE(NULLIF(BTRIM(enreach_call_audits.rules_version), ''), NULLIF(BTRIM(enreach_call_audits.audit_result->>'rulesVersion'), ''))"
            : "COALESCE(NULLIF(TRIM(enreach_call_audits.rules_version), ''), NULLIF(TRIM(json_extract(enreach_call_audits.audit_result, '$.rulesVersion')), ''))";

        $latestVersion = (clone $scope)
            ->whereRaw("{$versionExpression} IS NOT NULL")
            ->selectRaw("{$versionExpression} as rules_version")
            ->orderByDesc('enreach_call_audits.created_at')
            ->orderByDesc('enreach_call_audits.id')
            ->first()?->rules_version;

        if (! is_string($latestVersion) || trim($latestVersion) === '') {
            return [
                'version' => null,
                'excluded_audit_count' => 0,
                'blocks' => [],
            ];
        }

        $excludedAuditCount = (clone $scope)
            ->whereNotNull('enreach_call_audits.audit_result')
            ->whereRaw("{$versionExpression} IS NOT NULL AND {$versionExpression} <> ?", [$latestVersion])
            ->distinct('enreach_call_audits.id')
            ->count('enreach_call_audits.id');

        $rows = $driver === 'pgsql'
            ? $this->criteriaComplianceFromPostgres($scope, $versionExpression, $latestVersion)
            : $this->criteriaComplianceFromFallback($scope, $versionExpression, $latestVersion);

        $blocks = [];

        foreach ($rows as $row) {
            $blockName = trim((string) ($row['block_name'] ?? ''));
            $blockKey = $blockName !== '' ? $blockName : '__without_block__';

            if (! isset($blocks[$blockKey])) {
                $blocks[$blockKey] = [
                    'name' => $blockName,
                    'order' => (int) ($row['criterion_order'] ?? 0),
                    'criteria' => [],
                ];
            }

            $applicableCount = (int) ($row['cumple_count'] ?? 0)
                + (int) ($row['partial_count'] ?? 0)
                + (int) ($row['no_cumple_count'] ?? 0);

            $blocks[$blockKey]['criteria'][] = [
                'id' => (string) ($row['criterion_id'] ?? ''),
                'name' => (string) ($row['criterion_name'] ?: ($row['criterion_id'] ?? '')),
                'order' => (int) ($row['criterion_order'] ?? 0),
                'percentage' => $applicableCount > 0
                    ? ((int) ($row['cumple_count'] ?? 0) * 100 + (int) ($row['partial_count'] ?? 0) * 50) / $applicableCount
                    : null,
                'evaluation_count' => $applicableCount,
                'counts' => [
                    'cumple' => (int) ($row['cumple_count'] ?? 0),
                    'parcial' => (int) ($row['partial_count'] ?? 0),
                    'no_cumple' => (int) ($row['no_cumple_count'] ?? 0),
                    'no_aplicable' => (int) ($row['na_count'] ?? 0),
                    'no_evaluable' => (int) ($row['ne_count'] ?? 0),
                ],
            ];
        }

        uasort($blocks, fn (array $left, array $right): int => $left['order'] <=> $right['order']);

        foreach ($blocks as &$block) {
            usort($block['criteria'], fn (array $left, array $right): int => $left['order'] <=> $right['order']);
        }
        unset($block);

        return [
            'version' => $latestVersion,
            'excluded_audit_count' => $excludedAuditCount,
            'blocks' => array_values($blocks),
        ];
    }

    private function criteriaComplianceFromPostgres($scope, string $versionExpression, string $version): array
    {
        $criterionNameExpression = "COALESCE(NULLIF(criterion.value->>'nombre', ''), NULLIF(criterion.value->>'name', ''), NULLIF(score_criterion.value->>'nombre', ''), NULLIF(score_criterion.value->>'name', ''), criterion.value->>'id')";
        $blockExpression = "COALESCE(NULLIF(criterion.value->>'bloque', ''), NULLIF(criterion.value->>'grupo', ''), NULLIF(criterion.value->>'categoria', ''), NULLIF(criterion.value->>'seccion', ''), NULLIF(criterion.value->>'block', ''), NULLIF(criterion.value->>'group', ''), NULLIF(criterion.value->'bloque'->>'nombre', ''), NULLIF(score_criterion.value->>'bloque', ''), NULLIF(score_criterion.value->>'grupo', ''), NULLIF(score_criterion.value->>'categoria', ''), NULLIF(score_criterion.value->>'seccion', ''), NULLIF(score_criterion.value->'bloque'->>'nombre', ''))";

        $expanded = $scope
            ->crossJoin(DB::raw("LATERAL jsonb_array_elements(COALESCE(enreach_call_audits.audit_result->'evaluation'->'criterios', '[]'::jsonb)) WITH ORDINALITY AS criterion(value, position)"))
            ->leftJoin(DB::raw("LATERAL jsonb_array_elements(COALESCE(enreach_call_audits.audit_result->'score'->'criterios', '[]'::jsonb)) AS score_criterion(value)"), function ($join): void {
                $join->on(DB::raw("score_criterion.value->>'id'"), '=', DB::raw("criterion.value->>'id'"));
            })
            ->whereRaw("{$versionExpression} = ?", [$version])
            ->selectRaw('enreach_call_audits.id as audit_id')
            ->selectRaw("criterion.value->>'id' as criterion_id")
            ->selectRaw("{$criterionNameExpression} as criterion_name")
            ->selectRaw("{$blockExpression} as block_name")
            ->selectRaw("criterion.value->>'valoracion' as status")
            ->selectRaw('criterion.position as criterion_order')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY enreach_call_audits.id, criterion.value->>'id' ORDER BY criterion.position) as criterion_rank");

        $query = $scope->getConnection()->query()
            ->fromSub($expanded, 'criteria')
            ->where('criterion_rank', 1)
            ->select('criterion_id', 'criterion_name', 'block_name')
            ->selectRaw('MIN(criterion_order) as criterion_order')
            ->selectRaw("COUNT(CASE WHEN status = 'Cumple' THEN audit_id END) as cumple_count")
            ->selectRaw("COUNT(CASE WHEN status = 'Cumple parcialmente' THEN audit_id END) as partial_count")
            ->selectRaw("COUNT(CASE WHEN status = 'No cumple' THEN audit_id END) as no_cumple_count")
            ->selectRaw("COUNT(CASE WHEN status = 'N/A' THEN audit_id END) as na_count")
            ->selectRaw("COUNT(CASE WHEN status = 'N/E' THEN audit_id END) as ne_count")
            ->groupBy('criterion_id', 'criterion_name', 'block_name')
            ->orderBy('criterion_order');

        return $query->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function criteriaComplianceMatrix(array $zoneOptions, array $dateBounds, ?string $userType = null): array
    {
        $scope = $this->baseAuditQuery($userType)
            ->where('enreach_call_audits.created_at', '>=', $dateBounds[0])
            ->where('enreach_call_audits.created_at', '<', $dateBounds[1]);
        $driver = $scope->getConnection()->getDriverName();
        $versionExpression = $driver === 'pgsql'
            ? "COALESCE(NULLIF(BTRIM(enreach_call_audits.rules_version), ''), NULLIF(BTRIM(enreach_call_audits.audit_result->>'rulesVersion'), ''))"
            : "COALESCE(NULLIF(TRIM(enreach_call_audits.rules_version), ''), NULLIF(TRIM(json_extract(enreach_call_audits.audit_result, '$.rulesVersion')), ''))";
        $latestVersion = (clone $scope)
            ->whereRaw("{$versionExpression} IS NOT NULL")
            ->selectRaw("{$versionExpression} as rules_version")
            ->orderByDesc('enreach_call_audits.created_at')
            ->orderByDesc('enreach_call_audits.id')
            ->first()?->rules_version;

        if (! is_string($latestVersion) || trim($latestVersion) === '') {
            return ['version' => null, 'excluded_audit_count' => 0, 'blocks' => []];
        }

        $excludedAuditCount = (clone $scope)
            ->whereNotNull('enreach_call_audits.audit_result')
            ->whereRaw("{$versionExpression} IS NOT NULL AND {$versionExpression} <> ?", [$latestVersion])
            ->distinct('enreach_call_audits.id')
            ->count('enreach_call_audits.id');

        $rows = $driver === 'pgsql'
            ? $this->criteriaMatrixRowsFromPostgres($scope, $versionExpression, $latestVersion)
            : $this->criteriaMatrixRowsFromFallback($scope, $versionExpression, $latestVersion);

        $employeeZones = [];
        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereNotNull('dealership_id')
            ->whereHas('assignedDealership')
            ->with('assignedDealership:id,zone_id')
            ->get(['id', 'salesforce_user_id', 'dealership_id']);

        foreach ($users as $user) {
            $employeeId = trim((string) $user->salesforce_user_id);
            $assignedZoneId = $user->assignedDealership?->zone_id;

            if ($employeeId === '' || $assignedZoneId === null || ! array_key_exists((int) $assignedZoneId, $zoneOptions)) {
                continue;
            }

            $employeeZones[$employeeId][(int) $assignedZoneId] = true;
        }

        $employeeToZone = collect($employeeZones)
            ->filter(fn (array $zones): bool => count($zones) === 1)
            ->map(fn (array $zones): int => (int) array_key_first($zones));
        $criteria = [];

        foreach ($rows as $row) {
            $criterionId = (string) ($row['criterion_id'] ?? '');
            $blockName = trim((string) ($row['block_name'] ?? ''));
            $key = $criterionId . '|' . $blockName;

            if ($criterionId === '') {
                continue;
            }

            if (! isset($criteria[$key])) {
                $criteria[$key] = [
                    'id' => $criterionId,
                    'name' => (string) ($row['criterion_name'] ?: $criterionId),
                    'block' => $blockName,
                    'order' => (int) ($row['criterion_order'] ?? 0),
                    'national' => $this->emptyCriteriaCounts(),
                    'zones' => [],
                ];
            }

            $employeeId = trim((string) ($row['employee_id'] ?? ''));
            $this->addCriteriaCounts($criteria[$key]['national'], $row);
            $resolvedZone = $employeeToZone->get($employeeId);

            if ($resolvedZone !== null) {
                $criteria[$key]['zones'][$resolvedZone] ??= $this->emptyCriteriaCounts();
                $this->addCriteriaCounts($criteria[$key]['zones'][$resolvedZone], $row);
            }
        }

        $blocks = [];

        foreach ($criteria as $criterion) {
            $blockKey = $criterion['block'] !== '' ? $criterion['block'] : '__without_block__';
            $blocks[$blockKey] ??= [
                'name' => $criterion['block'],
                'order' => $criterion['order'],
                'criteria' => [],
            ];
            $blocks[$blockKey]['order'] = min($blocks[$blockKey]['order'], $criterion['order']);
            $blocks[$blockKey]['criteria'][] = [
                'id' => $criterion['id'],
                'name' => $criterion['name'],
                'order' => $criterion['order'],
                'cells' => [
                    'national' => $this->criteriaCell($criterion['national']),
                    'zones' => collect($criterion['zones'])->mapWithKeys(fn (array $counts, int|string $zoneId): array => [(string) $zoneId => $this->criteriaCell($counts)])->all(),
                ],
            ];
        }

        uasort($blocks, fn (array $left, array $right): int => $left['order'] <=> $right['order']);
        foreach ($blocks as &$block) {
            usort($block['criteria'], fn (array $left, array $right): int => $left['order'] <=> $right['order']);
        }
        unset($block);

        return [
            'version' => $latestVersion,
            'excluded_audit_count' => $excludedAuditCount,
            'blocks' => array_values($blocks),
            'zones' => collect($zoneOptions)->map(fn (string $name, int|string $id): array => ['id' => (int) $id, 'name' => $name])->values()->all(),
            'national_label' => count($zoneOptions) === Zone::query()->count() ? 'Nacional' : 'Ámbito visible',
        ];
    }

    private function criteriaMatrixRowsFromPostgres($scope, string $versionExpression, string $version): array
    {
        $criterionNameExpression = "COALESCE(NULLIF(criterion.value->>'nombre', ''), NULLIF(criterion.value->>'name', ''), NULLIF(score_criterion.value->>'nombre', ''), NULLIF(score_criterion.value->>'name', ''), criterion.value->>'id')";
        $blockExpression = "COALESCE(NULLIF(criterion.value->>'bloque', ''), NULLIF(criterion.value->>'grupo', ''), NULLIF(criterion.value->>'categoria', ''), NULLIF(criterion.value->>'seccion', ''), NULLIF(criterion.value->>'block', ''), NULLIF(criterion.value->>'group', ''), NULLIF(criterion.value->'bloque'->>'nombre', ''), NULLIF(score_criterion.value->>'bloque', ''), NULLIF(score_criterion.value->>'grupo', ''), NULLIF(score_criterion.value->>'categoria', ''), NULLIF(score_criterion.value->>'seccion', ''), NULLIF(score_criterion.value->'bloque'->>'nombre', ''))";
        $employeeExpression = $this->employeeIdExpression('pgsql');
        $expanded = $scope
            ->crossJoin(DB::raw("LATERAL jsonb_array_elements(COALESCE(enreach_call_audits.audit_result->'evaluation'->'criterios', '[]'::jsonb)) WITH ORDINALITY AS criterion(value, position)"))
            ->leftJoin(DB::raw("LATERAL jsonb_array_elements(COALESCE(enreach_call_audits.audit_result->'score'->'criterios', '[]'::jsonb)) AS score_criterion(value)"), function ($join): void {
                $join->on(DB::raw("score_criterion.value->>'id'"), '=', DB::raw("criterion.value->>'id'"));
            })
            ->whereRaw("{$versionExpression} = ?", [$version])
            ->selectRaw('enreach_call_audits.id as audit_id')
            ->selectRaw("{$employeeExpression} as employee_id")
            ->selectRaw("criterion.value->>'id' as criterion_id")
            ->selectRaw("{$criterionNameExpression} as criterion_name")
            ->selectRaw("{$blockExpression} as block_name")
            ->selectRaw("criterion.value->>'valoracion' as status")
            ->selectRaw('criterion.position as criterion_order')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY enreach_call_audits.id, criterion.value->>'id' ORDER BY criterion.position) as criterion_rank");

        return $scope->getConnection()->query()
            ->fromSub($expanded, 'criteria')
            ->where('criterion_rank', 1)
            ->select('employee_id', 'criterion_id', 'criterion_name', 'block_name')
            ->selectRaw('MIN(criterion_order) as criterion_order')
            ->selectRaw("COUNT(CASE WHEN status = 'Cumple' THEN audit_id END) as cumple_count")
            ->selectRaw("COUNT(CASE WHEN status = 'Cumple parcialmente' THEN audit_id END) as partial_count")
            ->selectRaw("COUNT(CASE WHEN status = 'No cumple' THEN audit_id END) as no_cumple_count")
            ->selectRaw("COUNT(CASE WHEN status = 'N/A' THEN audit_id END) as na_count")
            ->selectRaw("COUNT(CASE WHEN status = 'N/E' THEN audit_id END) as ne_count")
            ->groupBy('employee_id', 'criterion_id', 'criterion_name', 'block_name')
            ->orderBy('criterion_order')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
    }

    private function criteriaMatrixRowsFromFallback($scope, string $versionExpression, string $version): array
    {
        $rows = [];

        foreach ((clone $scope)->whereRaw("{$versionExpression} = ?", [$version])->get(['enreach_call_audits.audit_result']) as $audit) {
            $result = is_array($audit->audit_result) ? $audit->audit_result : [];
            $scoreCriteria = collect($result['score']['criterios'] ?? [])->filter(fn (mixed $item): bool => is_array($item) && isset($item['id']))->keyBy(fn (array $item): string => (string) $item['id']);
            $seen = [];
            $evaluationCriteria = $result['evaluation']['criterios'] ?? [];

            if (! is_array($evaluationCriteria)) {
                continue;
            }

            foreach (array_values($evaluationCriteria) as $position => $criterion) {
                if (! is_array($criterion) || ! isset($criterion['id']) || isset($seen[(string) $criterion['id']])) {
                    continue;
                }

                $seen[(string) $criterion['id']] = true;
                $metadata = $scoreCriteria->get((string) $criterion['id'], []);
                $key = trim((string) $criterion['id']) . '|' . trim((string) ($criterion['bloque'] ?? $criterion['grupo'] ?? $criterion['categoria'] ?? $criterion['seccion'] ?? $metadata['bloque'] ?? '')) . '|' . trim((string) ($result['attribution']['employeeId'] ?? ''));
                $rows[$key] ??= [
                    'employee_id' => trim((string) ($result['attribution']['employeeId'] ?? '')),
                    'criterion_id' => (string) $criterion['id'],
                    'criterion_name' => (string) ($criterion['nombre'] ?? $criterion['name'] ?? $metadata['nombre'] ?? $metadata['name'] ?? $criterion['id']),
                    'block_name' => (string) ($criterion['bloque'] ?? $criterion['grupo'] ?? $criterion['categoria'] ?? $criterion['seccion'] ?? $metadata['bloque'] ?? ''),
                    'criterion_order' => $position + 1,
                    'cumple_count' => 0, 'partial_count' => 0, 'no_cumple_count' => 0, 'na_count' => 0, 'ne_count' => 0,
                ];
                $status = $criterion['valoracion'] ?? null;
                if ($status === 'Cumple') $rows[$key]['cumple_count']++;
                elseif ($status === 'Cumple parcialmente') $rows[$key]['partial_count']++;
                elseif ($status === 'No cumple') $rows[$key]['no_cumple_count']++;
                elseif ($status === 'N/A') $rows[$key]['na_count']++;
                elseif ($status === 'N/E') $rows[$key]['ne_count']++;
            }
        }

        return array_values($rows);
    }

    private function emptyCriteriaCounts(): array
    {
        return ['cumple_count' => 0, 'partial_count' => 0, 'no_cumple_count' => 0, 'na_count' => 0, 'ne_count' => 0];
    }

    private function addCriteriaCounts(array &$target, array $row): void
    {
        foreach (array_keys($this->emptyCriteriaCounts()) as $key) {
            $target[$key] = ($target[$key] ?? 0) + (int) ($row[$key] ?? 0);
        }
    }

    private function criteriaCell(array $counts): array
    {
        $evaluables = (int) ($counts['cumple_count'] ?? 0) + (int) ($counts['partial_count'] ?? 0) + (int) ($counts['no_cumple_count'] ?? 0);

        return [
            'percentage' => $evaluables > 0
                ? ((int) ($counts['cumple_count'] ?? 0) * 100 + (int) ($counts['partial_count'] ?? 0) * 50) / $evaluables
                : null,
            'evaluation_count' => $evaluables,
            'counts' => [
                'cumple' => (int) ($counts['cumple_count'] ?? 0),
                'parcial' => (int) ($counts['partial_count'] ?? 0),
                'no_cumple' => (int) ($counts['no_cumple_count'] ?? 0),
                'no_aplicable' => (int) ($counts['na_count'] ?? 0),
                'no_evaluable' => (int) ($counts['ne_count'] ?? 0),
            ],
        ];
    }

    private function criteriaComplianceFromFallback($scope, string $versionExpression, string $version): array
    {
        $rows = [];

        foreach ((clone $scope)->whereRaw("{$versionExpression} = ?", [$version])->get(['enreach_call_audits.id', 'enreach_call_audits.audit_result']) as $audit) {
            $result = is_array($audit->audit_result) ? $audit->audit_result : [];
            $criteria = $result['evaluation']['criterios'] ?? [];
            $scoreCriteria = collect($result['score']['criterios'] ?? [])
                ->filter(fn (mixed $criterion): bool => is_array($criterion) && isset($criterion['id']))
                ->keyBy(fn (array $criterion): string => (string) $criterion['id']);

            if (! is_array($criteria)) {
                continue;
            }

            $seen = [];

            foreach (array_values($criteria) as $position => $criterion) {
                if (! is_array($criterion) || ! isset($criterion['id']) || isset($seen[(string) $criterion['id']])) {
                    continue;
                }

                $seen[(string) $criterion['id']] = true;
                $status = $criterion['valoracion'] ?? null;
                $metadata = $scoreCriteria->get((string) $criterion['id'], []);
                $row = [
                    'criterion_id' => (string) $criterion['id'],
                    'criterion_name' => (string) ($criterion['nombre'] ?? $criterion['name'] ?? $metadata['nombre'] ?? $metadata['name'] ?? $criterion['id']),
                    'block_name' => (string) ($criterion['bloque'] ?? $criterion['grupo'] ?? $criterion['categoria'] ?? $criterion['seccion'] ?? $criterion['block'] ?? $criterion['group'] ?? $metadata['bloque'] ?? $metadata['grupo'] ?? $metadata['categoria'] ?? $metadata['seccion'] ?? ''),
                    'criterion_order' => $position + 1,
                    'cumple_count' => 0,
                    'partial_count' => 0,
                    'no_cumple_count' => 0,
                    'na_count' => 0,
                    'ne_count' => 0,
                ];
                $key = $row['criterion_id'] . '|' . $row['block_name'];

                if (! isset($rows[$key])) {
                    $rows[$key] = $row;
                }

                if ($status === 'Cumple') {
                    $rows[$key]['cumple_count']++;
                } elseif ($status === 'Cumple parcialmente') {
                    $rows[$key]['partial_count']++;
                } elseif ($status === 'No cumple') {
                    $rows[$key]['no_cumple_count']++;
                } elseif ($status === 'N/A') {
                    $rows[$key]['na_count']++;
                } elseif ($status === 'N/E') {
                    $rows[$key]['ne_count']++;
                }
            }
        }

        return array_values($rows);
    }

    private function delegationRanking(array $zoneOptions, ?int $zoneId, string $sort, string $direction, array $dateBounds, ?string $userType = null): array
    {
        $dealershipQuery = Dealership::query()
            ->when($zoneId !== null, fn ($query) => $query->where('zone_id', $zoneId))
            ->orderBy('name')
            ->orderBy('id');
        $dealerships = $dealershipQuery->get(['id', 'name', 'zone_id']);

        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereNotNull('dealership_id')
            ->when($zoneId !== null, fn ($query) => $query->whereHas('assignedDealership', fn ($dealershipQuery) => $dealershipQuery->where('zone_id', $zoneId)))
            ->with('assignedDealership:id,zone_id')
            ->get(['id', 'salesforce_user_id', 'dealership_id']);

        $employeeDealerships = [];

        foreach ($users as $user) {
            $employeeId = trim((string) $user->salesforce_user_id);
            $dealershipId = $user->dealership_id;

            if ($employeeId === '' || $dealershipId === null || $user->assignedDealership === null) {
                continue;
            }

            $employeeDealerships[$employeeId][(int) $dealershipId] = true;
        }

        $employeeToDealership = collect($employeeDealerships)
            ->filter(fn (array $dealershipIds): bool => count($dealershipIds) === 1)
            ->map(fn (array $dealershipIds): int => (int) array_key_first($dealershipIds));
        $statsByDealership = [];
        $employeeIds = $employeeToDealership->keys()->all();

        if ($employeeIds !== []) {
            $query = $this->baseAuditQuery($userType);
            $query
                ->where('enreach_call_audits.created_at', '>=', $dateBounds[0])
                ->where('enreach_call_audits.created_at', '<', $dateBounds[1]);
            $driver = $query->getConnection()->getDriverName();
            $employeeExpression = $this->employeeIdExpression($driver);
            $coverageExpression = $this->coverageSortExpression($driver);
            $requiresListeningExpression = $this->requiresListeningExpression($driver);
            $stats = $query
                ->whereIn(DB::raw($employeeExpression), $employeeIds)
                ->selectRaw($employeeExpression . ' as employee_id')
                ->selectRaw('COUNT(*) as audit_count')
                ->selectRaw('SUM(enreach_call_audits.score) as score_sum')
                ->selectRaw('COUNT(enreach_call_audits.score) as score_count')
                ->selectRaw("SUM(CASE WHEN {$coverageExpression} IS NULL THEN 0 ELSE {$coverageExpression} END) as coverage_sum")
                ->selectRaw("COUNT({$coverageExpression}) as coverage_count")
                ->selectRaw("COUNT(CASE WHEN {$requiresListeningExpression} THEN 1 END) as critical_count")
                ->groupBy(DB::raw($employeeExpression))
                ->get();

            foreach ($stats as $stat) {
                $employeeId = (string) $stat->employee_id;
                $dealershipId = $employeeToDealership->get($employeeId);

                if ($dealershipId === null) {
                    continue;
                }

                if (! isset($statsByDealership[$dealershipId])) {
                    $statsByDealership[$dealershipId] = [
                        'audit_count' => 0,
                        'score_sum' => 0.0,
                        'score_count' => 0,
                        'coverage_sum' => 0.0,
                        'coverage_count' => 0,
                        'critical_count' => 0,
                    ];
                }

                $statsByDealership[$dealershipId]['audit_count'] += (int) $stat->audit_count;
                $statsByDealership[$dealershipId]['score_sum'] += (float) ($stat->score_sum ?? 0);
                $statsByDealership[$dealershipId]['score_count'] += (int) $stat->score_count;
                $statsByDealership[$dealershipId]['coverage_sum'] += (float) ($stat->coverage_sum ?? 0);
                $statsByDealership[$dealershipId]['coverage_count'] += (int) $stat->coverage_count;
                $statsByDealership[$dealershipId]['critical_count'] += (int) $stat->critical_count;
            }
        }

        $rows = $dealerships->map(function (Dealership $dealership) use ($statsByDealership, $zoneOptions): array {
            $stats = $statsByDealership[$dealership->id] ?? [
                'audit_count' => 0,
                'score_sum' => 0.0,
                'score_count' => 0,
                'coverage_sum' => 0.0,
                'coverage_count' => 0,
                'critical_count' => 0,
            ];

            return [
                'id' => (int) $dealership->id,
                'delegation' => (string) $dealership->name,
                'zone' => $zoneOptions[(int) $dealership->zone_id] ?? 'Sin zona',
                'score' => $stats['score_count'] > 0 ? $stats['score_sum'] / $stats['score_count'] : null,
                'audit_count' => $stats['audit_count'],
                'coverage' => $stats['coverage_count'] > 0 ? $stats['coverage_sum'] / $stats['coverage_count'] : null,
                'critical_count' => $stats['critical_count'],
            ];
        })->values()->all();

        usort($rows, function (array $left, array $right) use ($sort, $direction): int {
            $leftValue = $left[$sort === 'delegation' ? 'delegation' : ($sort === 'zone' ? 'zone' : ($sort === 'audits' ? 'audit_count' : ($sort === 'critical' ? 'critical_count' : $sort)))];
            $rightValue = $right[$sort === 'delegation' ? 'delegation' : ($sort === 'zone' ? 'zone' : ($sort === 'audits' ? 'audit_count' : ($sort === 'critical' ? 'critical_count' : $sort)))];
            $leftMissing = $leftValue === null;
            $rightMissing = $rightValue === null;

            if ($leftMissing !== $rightMissing) {
                return $leftMissing ? 1 : -1;
            }

            if ($leftValue !== $rightValue) {
                $comparison = is_string($leftValue) || is_string($rightValue)
                    ? strcasecmp((string) $leftValue, (string) $rightValue)
                    : ($leftValue <=> $rightValue);

                return $direction === 'asc' ? $comparison : -$comparison;
            }

            $nameComparison = strcasecmp($left['delegation'], $right['delegation']);

            return $nameComparison !== 0 ? $nameComparison : ($left['id'] <=> $right['id']);
        });

        return $rows;
    }

    private function commercialUsersFor(Collection $audits): array
    {
        $employeeIds = $audits
            ->map(fn (EnreachCallAudit $audit): ?string => $audit->employeeId())
            ->filter()
            ->unique()
            ->values();

        if ($employeeIds->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('salesforce_user_id', $employeeIds->all())
            ->get(['id', 'salesforce_user_id', 'name', 'avatar_path'])
            ->groupBy('salesforce_user_id')
            ->filter(fn (Collection $users): bool => $users->count() === 1 && filled($users->first()->name))
            ->map(fn (Collection $users): User => $users->first())
            ->all();
    }

    private function salesforceIdsForZone(int $zoneId): Collection
    {
        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereNotNull('dealership_id')
            ->whereHas('assignedDealership')
            ->with('assignedDealership:id,zone_id')
            ->get(['id', 'salesforce_user_id', 'dealership_id']);
        $employeeZones = [];

        foreach ($users as $user) {
            $employeeId = trim((string) $user->salesforce_user_id);
            $assignedZoneId = $user->assignedDealership?->zone_id;

            if ($employeeId === '' || $assignedZoneId === null) {
                continue;
            }

            $employeeZones[$employeeId][(int) $assignedZoneId] = true;
        }

        return collect($employeeZones)
            ->filter(fn (array $zones): bool => count($zones) === 1 && isset($zones[$zoneId]))
            ->keys()
            ->values();
    }

    private function commercialOptions(?Collection $allowedSalesforceIds = null): array
    {
        $driver = (new EnreachCallAudit)->getConnection()->getDriverName();
        $employeeIdExpression = $this->employeeIdExpression($driver);
        $employeeIds = EnreachCallAudit::query()
            ->join('enreach_call_transcriptions', 'enreach_call_transcriptions.id', '=', 'enreach_call_audits.transcription_id')
            ->where('enreach_call_transcriptions.audited_by_ai', true)
            ->whereNotNull('enreach_call_audits.audit_result')
            ->selectRaw($employeeIdExpression . ' as employee_id')
            ->distinct()
            ->pluck('employee_id')
            ->filter(fn (mixed $employeeId): bool => is_scalar($employeeId) && trim((string) $employeeId) !== '')
            ->map(fn (mixed $employeeId): string => (string) $employeeId)
            ->values();

        if ($employeeIds->isEmpty()) {
            return [];
        }

        if ($allowedSalesforceIds !== null) {
            $employeeIds = $employeeIds->intersect($allowedSalesforceIds)->values();

            if ($employeeIds->isEmpty()) {
                return [];
            }
        }

        $users = User::query()
            ->whereNotNull('salesforce_user_id')
            ->where('salesforce_user_id', '<>', '')
            ->whereIn('salesforce_user_id', $employeeIds->all())
            ->get(['salesforce_user_id', 'name'])
            ->groupBy('salesforce_user_id')
            ->filter(fn (Collection $matches): bool => $matches->count() === 1 && filled($matches->first()->name))
            ->map(fn (Collection $matches): array => [
                'id' => (string) $matches->first()->salesforce_user_id,
                'name' => (string) $matches->first()->name,
            ])
            ->values();

        return $users
            ->mapWithKeys(fn (array $commercial): array => [
                $commercial['id'] => ['label' => $commercial['name']],
            ])
            ->sortBy('label')
            ->all();
    }

    private function dashboardDateRange(Request $request): array
    {
        $timezone = config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $defaults = [
            'date_from' => $today->subDays(29)->toDateString(),
            'date_to' => $today->toDateString(),
        ];
        $values = [
            'date_from' => $request->query('date_from', $defaults['date_from']),
            'date_to' => $request->query('date_to', $defaults['date_to']),
        ];
        $validator = Validator::make($values, [
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . $today->toDateString()],
        ], [
            'date_from.required' => 'Indica una fecha de inicio.',
            'date_to.required' => 'Indica una fecha de fin.',
            '*.date_format' => 'Usa una fecha válida con formato AAAA-MM-DD.',
            'date_to.before_or_equal' => 'La fecha Hasta no puede ser posterior a hoy.',
        ]);

        $validator->after(function ($validator) use ($values): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($values['date_to'] < $values['date_from']) {
                $validator->errors()->add('date_to', 'La fecha Hasta no puede ser anterior a Desde.');
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return [$values['date_from'], $values['date_to']];
    }

    private function auditDateBounds(string $dateFrom, string $dateTo): array
    {
        $displayTimezone = config('app.timezone', 'UTC');
        $storageTimezone = config('database.connections.enreach_ai.timezone', 'UTC');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $dateFrom, $displayTimezone)
            ->startOfDay()
            ->setTimezone($storageTimezone);
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $dateTo, $displayTimezone)
            ->addDay()
            ->startOfDay()
            ->setTimezone($storageTimezone);

        return [$from->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s')];
    }

    private function validDate(mixed $value): ?string
    {
        $date = is_string($value) ? trim($value) : '';

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return checkdate($month, $day, $year) ? $date : null;
    }

    private function employeeIdExpression(string $driver): string
    {
        return $driver === 'pgsql'
            ? "enreach_call_audits.audit_result->'attribution'->>'employeeId'"
            : "json_extract(enreach_call_audits.audit_result, '$.attribution.employeeId')";
    }

    private function requiresListeningExpression(string $driver): string
    {
        if ($driver === 'pgsql') {
            return "CASE WHEN enreach_call_audits.audit_result->'requiresListening' IS NOT NULL THEN CASE WHEN jsonb_typeof(enreach_call_audits.audit_result->'requiresListening') = 'boolean' THEN (enreach_call_audits.audit_result->>'requiresListening')::boolean ELSE false END ELSE CASE WHEN jsonb_typeof(enreach_call_audits.audit_result->'score'->'requiereEscucha') = 'boolean' THEN (enreach_call_audits.audit_result->'score'->>'requiereEscucha')::boolean ELSE false END END";
        }

        return "CASE WHEN json_type(enreach_call_audits.audit_result, '$.requiresListening') IS NOT NULL THEN CASE WHEN json_type(enreach_call_audits.audit_result, '$.requiresListening') = 'true' THEN 1 ELSE 0 END ELSE CASE WHEN json_type(enreach_call_audits.audit_result, '$.score.requiereEscucha') = 'true' THEN 1 ELSE 0 END END = 1";
    }

    private function coverageSortExpression(string $driver): string
    {
        return $driver === 'pgsql'
            ? "NULLIF(enreach_call_audits.audit_result->'score'->>'cobertura', '')::numeric"
            : "CAST(json_extract(enreach_call_audits.audit_result, '$.score.cobertura') AS REAL)";
    }
}
