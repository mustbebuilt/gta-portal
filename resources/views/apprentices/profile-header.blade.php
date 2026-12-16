@if(isset($apprentice) && auth()->check())
    @php($profileHeader = \App\Support\ApprenticeProfileHeader::for(auth()->user(), $apprentice, request(), $activeTab ?? null))
    @if($profileHeader)
        <section class="panel apprentice-profile-header" aria-label="Apprentice summary for {{ $apprentice->first_name }} {{ $apprentice->last_name }}" data-apprentice-profile-header="{{ $apprentice->id }}">
            <div class="work-row">
                <div>
                    <p class="eyebrow">{{ $apprentice->reference }} · {{ $apprentice->programmeLabel() ?? 'Programme not recorded' }}</p>
                    <p style="margin: 0;">
                        <strong>{{ $apprentice->first_name }} {{ $apprentice->last_name }}</strong>
                        @if($profileHeader['brag'])
                            · @include('shared.brag-badge', ['brag' => $profileHeader['brag']])
                        @endif
                    </p>
                    <p class="muted" style="margin: .25rem 0 0;">
                        Current block: <strong data-header-current-block>{{ $profileHeader['current_block'] }}</strong>
                        @if($profileHeader['attendance_pct'] !== null)
                            · Attendance: <strong>{{ round($profileHeader['attendance_pct']) }}%</strong>
                        @endif
                        @if($profileHeader['otj_headline'])
                            · OTJ: <strong>{{ $profileHeader['otj_headline']['recorded_hours'] !== null ? number_format((float) $profileHeader['otj_headline']['recorded_hours'], 2).'h' : 'Not available' }}</strong>
                            @if($profileHeader['otj_headline']['target_hours'] !== null)
                                of {{ number_format((float) $profileHeader['otj_headline']['target_hours'], 2) }}h planned
                            @endif
                        @endif
                        · Next review: <strong data-header-next-review>{{ $profileHeader['next_review'] }}</strong>
                        @if($profileHeader['open_actions_count'] !== null)
                            · <a href="{{ route('actions.index', $apprentice) }}">Open actions: <strong>{{ $profileHeader['open_actions_count'] }}</strong></a>
                        @endif
                        · Employer: <strong>{{ $profileHeader['employer_label'] }}</strong>
                        · Tutor: <strong>{{ $profileHeader['tutor_label'] }}</strong>
                    </p>
                </div>
                <div class="toolbar">
                    @if($profileHeader['completed_pdf_url'])
                        <a class="button" href="{{ $profileHeader['completed_pdf_url'] }}">Completed PDF</a>
                    @endif
                    @if(\App\Support\SupportAccess::anyRegister(auth()->user(), $apprentice) || \App\Support\LearningAccess::tutor(auth()->user(), $apprentice))
                        <a class="button" href="{{ route('support.index', $apprentice) }}#support-new-concern">Raise a concern</a>
                    @endif
                    @if(!empty($profileHeader['switcher']))
                        <details>
                            <summary>Switch apprentice</summary>
                            <ul data-apprentice-switcher>
                                @foreach(array_slice($profileHeader['switcher'], 0, 12) as $switchItem)
                                    <li><a href="{{ $switchItem['href'] }}">{{ $switchItem['label'] }}</a></li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            </div>

            <nav class="apprentice-profile-shortcuts" aria-label="Apprentice profile shortcuts" data-profile-shortcuts>
                @foreach($profileHeader['shortcuts'] as $shortcut)
                    <a class="button" href="{{ $shortcut['href'] }}" @if($shortcut['current']) aria-current="page" @endif>{{ $shortcut['label'] }}</a>
                @endforeach
                @if(\App\Support\PortalActions::hasPerson(auth()->user(), $apprentice))
                    <a href="{{ route('quick-actions.person', $apprentice) }}" style="margin-inline-start: auto; font-size: 12px; align-self: center;">All available actions for this apprentice</a>
                @endif
            </nav>
        </section>
    @endif
@endif
