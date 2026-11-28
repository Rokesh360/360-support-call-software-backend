<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExotelStatusWebhookRequest;
use App\Http\Requests\ListCallsRequest;
use App\Http\Requests\StoreCallRequest;
use App\Http\Requests\UpdateCallRequest;
use App\Http\Requests\UpdateEmployeeCallRequest;
use App\Models\Call;
use App\Repositories\CallRepository;
use App\Services\ExotelService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CallController extends Controller
{
    public function __construct(
        private ExotelService $exotel,
        private CallRepository $calls
    ) {}

    /** GET /api/calls */
    public function index(ListCallsRequest $request)
    {
        $exotel = $this->refreshExotelCalls();
        if ($exotel instanceof JsonResponse) {
            return $exotel;
        }

        return $this->paginatedResponse($this->calls->paginate($request->validated()), $exotel);
    }

    /** GET /api/calls/failed */
    public function failed()
    {
        $exotel = $this->refreshExotelCalls();
        if ($exotel instanceof JsonResponse) {
            return $exotel;
        }

        return $this->paginatedResponse($this->calls->paginateFailed(), $exotel);
    }

    public function employeeIndex(ListCallsRequest $request)
    {
        return response()->json(
            $this->calls->paginateForEmployee($request->user(), $request->validated())->toArray()
        );
    }

    public function employeeFailed(Request $request)
    {
        return response()->json(
            $this->calls->paginateFailedForEmployee($request->user())->toArray()
        );
    }

    public function employeeShow(Request $request, Call $call)
    {
        return $this->calls->findForEmployee($request->user(), $call) ?? abort(404);
    }

    public function employeeRecording(Request $request, Call $call)
    {
        abort_unless($this->calls->findForEmployee($request->user(), $call), 404);

        return $this->recording($call);
    }

    /** POST /api/calls : start click-to-call */
    public function store(StoreCallRequest $request)
    {
        $data = $request->validated();
        $call = $this->calls->createOutgoing($request->user()->id, $data);

        try {
            $res = $this->exotel->connectCall($data['agent_number'], $data['customer_number'], (string) $call->id);
            $call = $this->calls->update($call, [
                'call_sid' => $res['Sid'] ?? null,
                'status' => strtolower($res['Status'] ?? 'queued'),
                'started_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('Exotel connect failed', ['err' => $e->getMessage()]);
            $this->calls->update($call, ['status' => 'failed']);

            return response()->json(['message' => 'Could not place the call. Check Exotel credentials and numbers.'], 502);
        }

        return response()->json($call, 201);
    }

    /** GET /api/calls/{call} */
    public function show(Call $call)
    {
        return $call;
    }

    /** PATCH /api/employee/calls/{call} */
    public function employeeUpdate(UpdateEmployeeCallRequest $request, Call $call)
    {
        abort_unless($this->calls->findForEmployee($request->user(), $call), 404);
        abort_unless($call->status === 'completed', 422, 'You can update the outcome only after the call is completed.');

        return $this->calls->update($call, $request->validated() + ['dispositioned_at' => now()]);
    }

    /** GET /api/employee/calls/stats */
    public function employeeStats(Request $request)
    {
        $scope = $this->calls->ownedBy($request->user());
        $base  = fn() => Call::query()->tap($scope);

        $pending = fn() => $base()->where('status', 'completed')->whereNull('disposition');

        $byDate = $pending()->get(['id', 'started_at', 'created_at'])
            ->groupBy(fn($c) => \Carbon\Carbon::parse($c->started_at ?? $c->created_at)
                ->setTimezone('Asia/Kolkata')->toDateString())
            ->map->count()
            ->sortKeysDesc()
            ->take(60)
            ->map(fn($count, $date) => ['date' => $date, 'count' => $count])
            ->values();

        return response()->json([
            'total'           => $base()->count(),
            'completed'       => $base()->where('status', 'completed')->count(),
            'resolved'        => $base()->where('disposition', 'resolved')->count(),
            'follow_up'       => $base()->where('disposition', 'follow-up')->count(),
            'escalated'       => $base()->where('disposition', 'escalated')->count(),
            'pending'         => $pending()->count(),
            'failed'          => $base()->whereIn('status', CallRepository::UNSUCCESSFUL)->count(),
            'pending_by_date' => $byDate,
        ]);
    }

    // private function authorizeOwnCall($user, Call $call): void
    // {
    //     abort_unless(
    //         $call->agent_id === $user->id,
    //         403,
    //         'You are not authorized to update this call.'
    //     );
    // }

    /** GET /api/calls/{call}/recording */
    public function recording(Call $call)
    {
        abort_unless($call->recording_url, 404, 'No recording is available for this call.');

        $parts = parse_url($call->recording_url);
        abort_unless(
            ($parts['scheme'] ?? '') === 'https' && str_ends_with($parts['host'] ?? '', '.exotel.com'),
            422,
            'Unsupported recording host.'
        );

        $upstream = Http::withBasicAuth(config('exotel.api_key'), config('exotel.api_token'))
            ->timeout(30)
            ->withOptions(['stream' => true])
            ->get($call->recording_url);

        if ($upstream->failed()) {
            Log::warning('Recording fetch failed', ['call' => $call->id, 'status' => $upstream->status()]);
            abort(502, 'Could not fetch the recording from Exotel.');
        }

        $body = $upstream->toPsrResponse()->getBody();

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(8192);
                flush();
            }
        }, 200, array_filter([
            'Content-Type' => 'audio/mpeg',
            'Content-Length' => $upstream->header('Content-Length'),
            'Cache-Control' => 'private, max-age=3600',
        ]));
    }

    /** PATCH /api/calls/{call} : agent notes + outcome after the call */
    public function update(UpdateCallRequest $request, Call $call)
    {
        return $this->calls->update($call, $request->validated());
    }

    /** POST /api/calls/{call}/sync : pull latest state from Exotel if a webhook was missed */
    public function sync(Call $call)
    {
        abort_unless($call->call_sid, 422, 'Call has no Exotel SID yet.');

        return $this->calls->updateFromExotel(
            $call,
            $this->exotel->getCallDetails($call->call_sid)
        );
    }

    /** POST|GET /api/webhooks/exotel/status : public, verified by secret */
    public function statusWebhook(ExotelStatusWebhookRequest $request)
    {
        $p = $request->all();
        $call = $this->calls->findFromWebhook($p) ?? $this->calls->createFromWebhook($p);
        $this->calls->updateFromExotel($call, $p);

        return response()->json(['ok' => true]);
    }

    public function stats()
    {
        try {
            $this->calls->syncFromExotel($this->exotel->getCallList()['calls']);
        } catch (Throwable $e) {
            Log::warning('Exotel sync failed, serving local stats', ['error' => $e->getMessage()]);
        }

        return response()->json($this->calls->stats());
    }

    private function refreshExotelCalls(): array|JsonResponse
    {

        if (! Cache::add('exotel:calls-synced', true, now()->addSeconds(10))) {
            return ['skipped' => true];
        }

        try {
            $callList = $this->exotel->getCallList();
            $synced = $this->calls->syncFromExotel($callList['calls']);
            $this->enrichDetails();

            return [
                'reported_total' => $callList['metadata']['Total'] ?? null,
                'fetched' => count($callList['calls']),
                'synced' => $synced,
            ];
        } catch (Throwable $e) {
            Cache::forget('exotel:calls-synced');
            Log::error('Could not fetch calls from Exotel', ['error' => $e->getMessage()]);

            return response()->json([
                'message' => 'Could not fetch calls from Exotel. Check the Exotel API configuration and try again.',
            ], 502);
        }
    }

    private function enrichDetails(): void
    {
        // a few per request keeps the list fast; the rest fill in on the next refresh
        Call::query()
            ->where('status', 'completed')
            ->whereNotNull('call_sid')
            ->whereNull('conversation_duration')
            ->latest('id')
            ->limit(8)
            ->get()
            ->each(function (Call $call) {
                try {
                    $this->calls->updateFromExotel($call, $this->exotel->getCallDetails($call->call_sid));
                } catch (Throwable $e) {
                    Log::warning('Call details fetch failed', ['call' => $call->id, 'error' => $e->getMessage()]);
                }
            });
    }

    private function paginatedResponse(LengthAwarePaginator $paginator, array $exotel): JsonResponse
    {
        return response()->json($paginator->toArray() + ['exotel' => $exotel]);
    }
}
