@if(isset($apprentice) && auth()->check())
    @include('apprentices.profile-header', ['apprentice' => $apprentice])
@endif
