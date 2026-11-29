<div class="gk-table" role="region" aria-label="Role permission matrix" tabindex="0">
    <table>
        <thead><tr>
            <th scope="col">Permission</th>
            @foreach ($matrix['roles'] as $role)<th scope="col">{{ $role }}</th>@endforeach
        </tr></thead>
        @foreach ($matrix['groups'] as $group => $permissions)
            <tbody>
                <tr><th scope="rowgroup" colspan="{{ count($matrix['roles']) + 1 }}">{{ $group }}</th></tr>
                @foreach ($permissions as [$label, $allowed])
                    <tr><th scope="row">{{ $label }}</th>
                        @foreach ($allowed as $grant)
                            <td><x-filament::badge :color="$grant ? 'success' : 'gray'">{{ $grant ? 'Granted' : '—' }}@unless($grant)<span class="fi-sr-only"> Not granted</span>@endunless</x-filament::badge></td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        @endforeach
    </table>
</div>
