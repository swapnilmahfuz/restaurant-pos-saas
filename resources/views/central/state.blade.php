@if ($restaurant->retired_at)
    <span class="cn-pill grey">Retired</span>
@elseif ($restaurant->approval_status === 'pending')
    <span class="cn-pill warn">Needs approval</span>
@elseif ($restaurant->is_active)
    <span class="cn-pill ok">Active</span>
@else
    <span class="cn-pill bad">Inactive</span>
@endif
