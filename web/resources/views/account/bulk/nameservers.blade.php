{{-- The same nameservers for all of them. --}}
<section class="panel" aria-labelledby="chosen-heading">
    <h2 id="chosen-heading">{{ __('The domains') }}</h2>
    @include('account.bulk.names')
</section>

<section class="panel" aria-labelledby="nameservers-heading">
    <h2 id="nameservers-heading">{{ __('Nameservers') }}</h2>
    @php($wrong = $bag->first('nameservers'))
    <form method="POST" action="{{ route('account.bulk.start', $run) }}" class="stack">
        @csrf
        <div class="field">
            <label for="bulk-nameservers">{{ __('Nameservers, one per line') }}</label>
            <textarea id="bulk-nameservers" name="nameservers" rows="4" required spellcheck="false" autocapitalize="off" aria-describedby="bulk-nameservers-hint" @if ($wrong) aria-invalid="true" @endif>{{ old('nameservers') }}</textarea>
            <p class="fine" id="bulk-nameservers-hint">{{ __('Ours are :nameservers. A domain that comes to them without a zone here gets an empty one, so its website and email stop until you add their records.', ['nameservers' => implode(', ', \App\Portfolio\BulkRuns::ourNameservers())]) }}</p>
        </div>
        <p><button type="submit" class="btn">{{ __('Change the nameservers') }}</button></p>
    </form>
</section>
