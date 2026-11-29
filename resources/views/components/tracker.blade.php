{{--
    <x-fulmo::tracker />: deprecated since 0.6.1, use <x-fulmo::scripts /> (or
    @fulmoScripts). It renders exactly the same tags and shares the
    once-per-request guard, so a layout that still carries it keeps working
    and never loads a script twice beside the new call.
--}}
@include('fulmo::components.scripts')
