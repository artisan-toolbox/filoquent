<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Storage maintenance · Filoquent</title>
    @include('filoquent::management.styles')
</head>
<body>
<a class="skip" href="#main">Skip to findings</a>
<div class="brand-bar">
    <div class="shell brand-line">
        <span class="brand"><img src="{{ $brandIcon }}" width="29" height="29" alt="">Filoquent</span>
        <span class="workspace">Maintenance</span>
        <span class="connection"><span>Connection</span> <code>{{ $activeConnection }}</code></span>
    </div>
</div>
<main id="main" class="shell">
    <header class="intro">
        <h1>Storage maintenance</h1>
        <p>Review quarantined objects and missing file references.</p>
    </header>

    @if (session('filoquent_status'))
        <p class="notice" role="status">{{ session('filoquent_status') }}</p>
    @endif

    <form class="filters" method="get" action="{{ route('filoquent.dashboard') }}" role="search" aria-label="Search maintenance findings">
        @if ($reviewed)<input type="hidden" name="reviewed" value="1">@endif
        @if (count($connections) > 1)
            <label for="connection">Connection
                <select id="connection" name="connection">
                    @foreach ($connections as $connection)
                        <option value="{{ $connection }}" @selected($connection === $activeConnection)>{{ $connection }}</option>
                    @endforeach
                </select>
            </label>
        @else
            <input type="hidden" name="connection" value="{{ $activeConnection }}">
        @endif
        <label class="search-field" for="search">Find a file
            <input id="search" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Exact filename or full path" maxlength="8192">
        </label>
        <label for="disk">Storage disk
            <input id="disk" type="text" name="disk" value="{{ $filters['disk'] ?? '' }}" placeholder="All disks" list="configured-disks" maxlength="255">
            <datalist id="configured-disks">
                @foreach (array_keys(config('filesystems.disks', [])) as $disk)<option value="{{ $disk }}"></option>@endforeach
            </datalist>
        </label>
        <button class="button primary" type="submit">Search</button>
        @if (isset($filters['q']) || isset($filters['disk']))
            <a class="clear" href="{{ route('filoquent.dashboard', array_diff_key($filters, ['q' => true, 'disk' => true])) }}">Clear filters</a>
        @endif
    </form>

    <nav class="jump" aria-label="Jump to report">
        <a href="#quarantine">Quarantine <span aria-hidden="true">↓</span></a>
        <a href="#missing-files">Missing files <span aria-hidden="true">↓</span></a>
    </nav>

    @include('filoquent::management.report', ['missing' => false, 'rows' => $quarantine, 'section' => 'quarantine'])
    @include('filoquent::management.report', ['missing' => true, 'rows' => $assetless, 'section' => 'missing-files'])
</main>
</body>
</html>
