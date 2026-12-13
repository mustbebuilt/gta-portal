@if(!empty($employerApprentices) && count($employerApprentices) > 0)
<section class="panel" aria-labelledby="employer-apprentices-summary-heading" data-employer-apprentices-summary>
    <h2 id="employer-apprentices-summary-heading">Your apprentices — progress, delivery &amp; key dates</h2>
    <div class="table-scroll" tabindex="0" role="region" aria-labelledby="employer-apprentices-summary-heading">
        <table>
            <thead>
                <tr>
                    <th scope="col">Apprentice &amp; programme</th>
                    <th scope="col">Current delivery stage</th>
                    <th scope="col">Progress</th>
                    <th scope="col">Key dates</th>
                    <th scope="col">GTA Tutor / contact</th>
                    <th scope="col">View</th>
                </tr>
            </thead>
            <tbody>
                @foreach($employerApprentices as $item)
                    <tr>
                        <th scope="row">
                            <strong>{{ $item['name'] }}</strong>
                            <div class="muted">{{ $item['reference'] }} · {{ $item['programme'] }}</div>
                        </th>
                        <td>{{ $item['current_block'] }}</td>
                        <td>
                            Tasks approved: <strong>{{ $item['tasks_approved'] }} / {{ $item['tasks_total'] }}</strong>
                            @if($item['attendance_pct'] !== null)
                                <div class="muted">Attendance: {{ round($item['attendance_pct']) }}%</div>
                            @endif
                        </td>
                        <td>
                            <div>Start: {{ $item['start_date'] }}</div>
                            <div>Next review: <strong>{{ $item['next_review'] }}</strong></div>
                            <div class="muted">Planned end: {{ $item['planned_end'] }}</div>
                        </td>
                        <td>
                            <div>Tutor: {{ $item['tutor_name'] }}</div>
                            @if($item['mentor_name'])
                                <div class="muted">Mentor: {{ $item['mentor_name'] }}</div>
                            @endif
                        </td>
                        <td class="toolbar">
                            <a class="button" href="{{ $item['journey_url'] }}">Journey</a>
                            <a class="button" href="{{ $item['progress_url'] }}">Progress</a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif

<section class="panel" aria-labelledby="employer-gta-contact-heading" data-employer-gta-contact>
    <h2 id="employer-gta-contact-heading">Contact GTA</h2>
    <p>Doncaster, Rotherham &amp; District Motor Trades GTA · Telephone: <strong>{{ \App\Support\PortalPrivacy::SUPPORT_PHONE }}</strong> · <a href="{{ route('privacy.public') }}#contact">GTA contact &amp; support details</a></p>
</section>
