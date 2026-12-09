<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use ArtisanToolbox\Filoquent\Support\ManagedScopes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/** @internal */
final readonly class Dashboard
{
    public function __construct(private ManagedScopes $scopes) {}

    public static function routes(): void
    {
        Route::middleware('web')->prefix('filoquent')->name('filoquent.')->group(function (): void {
            Route::get('/', [self::class, 'index'])->name('dashboard');
            Route::post('/assetless/{id}/acknowledge', [self::class, 'acknowledge'])
                ->where('id', '[0-9a-f]{64}')->name('assetless.acknowledge');
        });
    }

    public function index(Request $request): Response
    {
        $this->authorize();
        $connections = $this->connections();
        $connection = $this->connection($request, $connections);
        $reviewed = $request->boolean('reviewed');
        $filters = $this->filters($request, $connection);
        $sortByDisk = isset($filters['q']) && ! isset($filters['disk']);
        $quarantinePosition = $this->position($request, 'quarantine', $sortByDisk);
        $assetlessPosition = $this->position($request, 'assetless', $sortByDisk);
        $owners = [];
        foreach ($this->scopes->all() as $scope) {
            $owners[$scope->revision] = $scope->model.'::'.$scope->column;
        }

        try {
            $quarantineQuery = $connection->table('filoquent_quarantine')->useWritePdo();
            $assetlessQuery = $connection->table('filoquent_assetless')->useWritePdo();

            foreach ([[$quarantineQuery, $quarantinePosition], [$assetlessQuery, $assetlessPosition]] as [$query, $position]) {
                if (isset($filters['q'])) {
                    FindingSearch::apply($connection, $query, $filters['q']);
                }

                if ($sortByDisk) {
                    $query->orderBy('disk');

                    if ($position !== null) {
                        // Give the planner a composite range in addition to Laravel's expanded cursor predicate.
                        $query->whereRowValues(['disk', 'id'], $position->pointsToNextItems() ? '>' : '<', $position->parameters(['disk', 'id']));
                    }
                }

                if (isset($filters['disk'])) {
                    $query->where('disk', $filters['disk']);

                    if ($connection->getDriverName() === 'mysql') {
                        $query->whereRaw('CAST(disk AS BINARY) = CAST(? AS BINARY)', [$filters['disk']]);
                    }
                }
            }

            $quarantine = $quarantineQuery->orderBy('id')
                ->cursorPaginate(25, ['id', 'disk', 'path', 'checks', 'last_absent_on', 'authorized'], 'quarantine', $quarantinePosition)
                ->appends($filters + ['assetless' => $assetlessPosition?->encode()])->fragment('quarantine');

            $assetlessQuery->whereRaw('('.FindingSearch::REVIEWED.') = ?', [(int) $reviewed]);

            if ($connection->getDriverName() === 'mysql' && ! isset($filters['q']) && ! isset($filters['disk'])) {
                // The primary key can make a sparse report scan many rows in the other state.
                $assetlessQuery->forceIndex('filoquent_assetless_reviewed');
            }

            $assetless = $assetlessQuery->orderBy('id')
                ->cursorPaginate(25, ['id', 'route', 'owner', 'variant', 'disk', 'path', 'last_seen_at', 'acknowledged_at'], 'assetless', $assetlessPosition)
                ->appends($filters + ['quarantine' => $quarantinePosition?->encode()])->fragment('missing-files');
        } catch (QueryException) {
            abort(503, 'Filoquent maintenance data is unavailable on this connection.');
        }

        return response()->view('filoquent::management', [
            'brandIcon' => 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../logo/filoquent-icon.svg')),
            'connections' => $connections,
            'activeConnection' => $connection->getName(),
            'owners' => $owners,
            'quarantine' => $quarantine,
            'assetless' => $assetless,
            'reviewed' => $reviewed,
            'filters' => $filters,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function acknowledge(Request $request, string $id): RedirectResponse
    {
        $this->authorize();
        $connection = $this->connection($request, $this->connections());

        $filters = $this->filters($request, $connection);

        try {
            $issue = $connection->table('filoquent_assetless')->useWritePdo()->where('id', $id);
            $updated = (clone $issue)->whereNull('acknowledged_at')->update([
                'acknowledged_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            ]);
            abort_if($updated === 0 && ! $issue->exists(), 404);
        } catch (QueryException) {
            abort(503, 'Filoquent maintenance data is unavailable on this connection.');
        }

        return to_route('filoquent.dashboard', $filters)->withFragment('missing-files')
            ->with('filoquent_status', 'Missing file acknowledged.');
    }

    /** @return array{connection: string, reviewed?: string, q?: string, disk?: string} */
    private function filters(Request $request, Connection $connection): array
    {
        $filters = ['connection' => $connection->getName()];

        if ($request->boolean('reviewed')) {
            $filters['reviewed'] = '1';
        }

        // The web stack trims query inputs. A storage key or disk name may begin with a space.
        $queryString = $request->server('QUERY_STRING');
        parse_str(is_string($queryString) ? $queryString : '', $input);
        foreach (['q' => 8192, 'disk' => 255] as $name => $limit) {
            $value = $input[$name] ?? null;

            if ($value === null || $value === '') {
                continue;
            }
            abort_if(! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || mb_strlen($value) > $limit, 400);
            $filters[$name] = $value;
        }

        return $filters;
    }

    private function position(Request $request, string $name, bool $sortByDisk): ?Cursor
    {
        $value = $request->query($name);

        if ($value === null) {
            return null;
        }

        abort_if(! is_string($value) || strlen($value) > 4096, 400);
        $cursor = Cursor::fromEncoded($value);
        $data = $cursor?->toArray();
        abort_unless(is_array($data) && is_bool($data['_pointsToNextItems'] ?? null)
            && is_string($data['id'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $data['id']), 400);

        if ($sortByDisk) {
            abort_unless(is_string($data['disk'] ?? null) && mb_strlen($data['disk']) <= 255 && ! str_contains($data['disk'], "\0"), 400);
        }

        return $cursor;
    }

    private function authorize(): void
    {
        abort_unless(app()->environment('local') || (Gate::has('viewFiloquent') && Gate::allows('viewFiloquent')), 403);
    }

    /** @return list<string> */
    private function connections(): array
    {
        $connections = [DB::getDefaultConnection()];
        foreach ($this->scopes->all() as $scope) {
            $connections[] = $scope->connection->getName();
        }

        return array_values(array_unique($connections));
    }

    /** @param list<string> $allowed */
    private function connection(Request $request, array $allowed): Connection
    {
        $name = $request->query('connection', DB::getDefaultConnection());
        abort_if(! is_string($name) || ! in_array($name, $allowed, true) || str_ends_with($name, '::read'), 404);

        return DB::connection($name);
    }
}
