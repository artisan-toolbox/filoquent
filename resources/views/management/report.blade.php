<section id="{{ $section }}" class="report" aria-labelledby="{{ $section }}-title">
    <header class="report-heading">
        <div>
            <h2 id="{{ $section }}-title">{{ $missing ? 'Missing files' : 'Quarantine' }}</h2>
            <p>{{ $missing ? 'Owner references whose files could not be found.' : 'Stored objects under observation before removal.' }}</p>
        </div>
        @if ($missing)
            <nav class="switch" aria-label="Missing file status">
                <a href="{{ route('filoquent.dashboard', array_diff_key($filters, ['reviewed' => true])) }}#missing-files" @if (! $reviewed) aria-current="page" @endif>Open</a>
                <a href="{{ route('filoquent.dashboard', ['reviewed' => '1'] + $filters) }}#missing-files" @if ($reviewed) aria-current="page" @endif>Acknowledged</a>
            </nav>
        @endif
    </header>

    @if ($rows->isEmpty())
        <div class="empty">
            <strong>{{ isset($filters['q']) || isset($filters['disk']) ? 'No matching files.' : ($missing ? ($reviewed ? 'No acknowledged missing files.' : 'No open missing-file findings.') : 'No files are in quarantine.') }}</strong>
            @if (isset($filters['q']) || isset($filters['disk']))
                <span>Check the disk and the exact spelling of the filename or path.</span>
            @endif
            @if ($rows->cursor())
                <a href="{{ route('filoquent.dashboard', $filters) }}#{{ $section }}">Return to first page</a>
            @endif
        </div>
    @else
        <ul class="findings">
            @foreach ($rows as $row)
                <li class="finding">
                    <div class="file">
                        <details>
                            <summary title="{{ $row->path }}">
                                <span class="chevron" aria-hidden="true">›</span>
                                <span class="filename">{{ \Illuminate\Support\Str::afterLast($row->path, '/') }}</span>
                                <span class="sr-only">, full storage path</span>
                            </summary>
                            <code class="full-path">{{ $row->path }}</code>
                        </details>
                        <div class="badges">
                            <span class="badge disk"><span>Disk</span> {{ $row->disk }}</span>
                            @if ($missing)<span class="badge variant"><span>Variant</span> {{ $row->variant }}</span>@endif
                        </div>
                    </div>
                    <div class="detail">
                        @if ($missing)
                            <span class="label">Owner</span>
                            <span>{{ $owners[$row->route] ?? 'Unresolved route' }} <code>#{{ $row->owner }}</code></span>
                        @else
                            <span class="label">Consecutive checks</span>
                            <span>{{ $row->checks }}</span>
                        @endif
                    </div>
                    <div class="detail time">
                        <span class="label">{{ $missing ? ($reviewed ? 'Acknowledged' : 'Last seen') : 'Last absent' }} (UTC)</span>
                        <time>{{ $missing ? ($reviewed ? $row->acknowledged_at : $row->last_seen_at) : $row->last_absent_on }}</time>
                        @if ($missing && $reviewed)
                            <span class="label">Last seen (UTC)</span><time>{{ $row->last_seen_at }}</time>
                        @endif
                    </div>
                    <div class="action">
                        <span class="status {{ $missing ? ($reviewed ? 'resolved' : 'open') : ($row->authorized ? 'open' : 'waiting') }}">
                            {{ $missing ? ($reviewed ? 'Acknowledged' : 'Open') : ($row->authorized ? 'Removal authorized' : 'Under review') }}
                        </span>
                        @if ($missing && ! $reviewed)
                            <form method="post" action="{{ route('filoquent.assetless.acknowledge', ['id' => $row->id] + $filters) }}">
                                @csrf
                                <button class="acknowledge" type="submit" aria-label="Acknowledge {{ $row->path }} for owner {{ $row->owner }}, variant {{ $row->variant }}">Acknowledge</button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        <footer class="report-footer">
            <span>{{ trans_choice('{1} 1 finding on this page|[2,*] :count findings on this page', $rows->count(), ['count' => $rows->count()]) }}</span>
            @if ($rows->previousPageUrl() || $rows->nextPageUrl())
                <nav aria-label="{{ $missing ? 'Missing files' : 'Quarantine' }} pages">
                    @if ($rows->previousPageUrl()) <a class="button" rel="prev" href="{{ $rows->previousPageUrl() }}">Previous page</a> @endif
                    @if ($rows->nextPageUrl()) <a class="button" rel="next" href="{{ $rows->nextPageUrl() }}">Next page</a> @endif
                </nav>
            @endif
        </footer>
    @endif
</section>
