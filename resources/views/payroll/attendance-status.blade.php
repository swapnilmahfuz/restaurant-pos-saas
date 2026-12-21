@if (! $r->mark)<span class="hr-pill">Not marked</span>
@elseif ($r->mark->status === 'absent')<span class="hr-pill bad">Absent</span>
@elseif ($r->red)<span class="hr-pill red">Late {{ $r->late }} min · {{ $t12($r->mark->check_in) }}</span>
@elseif ($r->late)<span class="hr-pill warn">Late {{ $r->late }} min · {{ $t12($r->mark->check_in) }}</span>
@else<span class="hr-pill ok">{{ $r->mark->status === 'half' ? 'Half day' : 'On time' }}@if ($r->mark->check_in) · {{ $t12($r->mark->check_in) }}@endif</span>
@endif
