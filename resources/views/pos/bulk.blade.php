@extends('layout')
@section('title', 'Bulk menu upload')
@section('content')
    @include('pos.navigation')
    @php($format = \App\Domain\Pos\Money::display(...))
    @if ($errors->any())
        <ul class="errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    @if ($done)
        <section>
            <h2>{{ $done['added'] }} food {{ $done['added'] === 1 ? 'item' : 'items' }} added, {{ $done['categories'] }} new {{ $done['categories'] === 1 ? 'category' : 'categories' }} created</h2>
            @if ($done['skipped'] > 0)<p>{{ $done['skipped'] }} {{ $done['skipped'] === 1 ? 'row was' : 'rows were' }} left out (already on the menu or with an error).</p>@endif
            <p>Next, open each item with Edit and add its photo and description. Items without a photo show "No photo yet" in the list.</p>
            <p><a class="button" href="{{ route('staff.pos.items', $counter->branch) }}">Go to Food items</a> <a class="button" href="{{ route('staff.pos.bulk', $counter->branch) }}">Upload another file</a></p>
        </section>
    @elseif ($checked)
        <section>
            <h2>Check before adding</h2>
            <p>Nothing is saved yet. File: {{ $checked['counts']['add'] }} to add, {{ count($checked['new_categories']) }} new {{ count($checked['new_categories']) === 1 ? 'category' : 'categories' }}, {{ $checked['counts']['skip'] }} skipped, {{ $checked['counts']['error'] }} with errors.</p>
            @if ($checked['new_categories'])<p>New categories to be created: <b>{{ implode(', ', $checked['new_categories']) }}</b></p>@endif
            <div class="table-scroll"><table>
                <thead><tr><th>Row</th><th>Food</th><th>Category</th><th>Price</th><th>Tax</th><th>Result</th></tr></thead>
                <tbody>
                    @foreach ($checked['rows'] as $row)
                        <tr>
                            <td>{{ $row['line'] }}</td><td>{{ $row['name'] ?: '—' }}</td><td>{{ $row['category'] ?: '—' }}</td>
                            <td>{{ $row['price_minor'] ? $format($row['price_minor']) : '—' }}</td>
                            <td>@forelse ($row['taxes'] as $kind => $tax){{ \App\Domain\Pos\Tax::KINDS[$kind] }} {{ rtrim(rtrim(number_format($tax['bp'] / 100, 2), '0'), '.') }}% {{ $tax['incl'] ? 'included' : 'added' }}@if (! $loop->last) · @endif @empty{{ $row['status'] === 'error' ? '—' : 'No tax' }}@endforelse</td>
                            <td><span class="pill {{ $row['status'] === 'add' ? 'ok' : 'off' }}">{{ ['add' => 'Will add', 'skip' => 'Skip', 'error' => 'Error'][$row['status']] }}</span> <small>{{ $row['note'] }}</small></td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
            <div class="modal-actions">
                @if ($token)
                    <form method="POST" action="{{ route('staff.pos.bulk.confirm', $counter->branch) }}">@csrf<input type="hidden" name="token" value="{{ $token }}"><button type="submit">Add {{ $checked['counts']['add'] }} {{ $checked['counts']['add'] === 1 ? 'item' : 'items' }}@if ($checked['counts']['error']) (rows with errors are left out)@endif</button></form>
                @else
                    <p>No row can be added. Fix the file and upload it again.</p>
                @endif
                <a class="button" href="{{ route('staff.pos.bulk', $counter->branch) }}">Choose another file</a>
            </div>
        </section>
    @else
        <section>
            <h2>1. Download the template</h2>
            <p>One row per food item. Only these columns are used:</p>
            <div class="table-scroll"><table><thead><tr>@foreach ($header as $title)<th>{{ $title }}</th>@endforeach</tr></thead><tbody><tr><td>Chicken burger</td><td>Burgers</td><td>350</td><td>15</td><td>Yes</td><td></td><td></td><td>10</td><td>No</td></tr></tbody></table></div>
            <ul>
                <li>Food name, Category and Price are required. Price is the menu price, like <code>250</code> or <code>250.50</code>.</li>
                <li>VAT, SD and Service charge are optional. Type the percent, then Yes if it is already inside the price or No if it is added on top. Leave both empty for none.</li>
                <li>A category that is not in the system yet is created for you.</li>
                <li>A food item with the same name in the same category is skipped, never changed.</li>
                <li>Up to {{ $max }} rows. Photos and descriptions are added later, one item at a time.</li>
            </ul>
            <p><a class="button" href="{{ route('staff.pos.bulk.template', [$counter->branch, 'xlsx']) }}">Download template (Excel)</a> <a class="button" href="{{ route('staff.pos.bulk.template', [$counter->branch, 'csv']) }}">Download template (CSV)</a></p>
        </section>
        <section>
            <h2>2. Upload your file</h2>
            <form method="POST" enctype="multipart/form-data" action="{{ route('staff.pos.bulk.check', $counter->branch) }}">
                @csrf
                <label>Excel (.xlsx) or CSV file <input type="file" name="file" accept=".xlsx,.csv" required></label>
                <button type="submit">Check the file</button>
            </form>
        </section>
    @endif
@endsection
