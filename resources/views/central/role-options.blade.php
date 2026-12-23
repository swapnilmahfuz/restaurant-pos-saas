<label>Role
    <select name="role">
        @foreach ($roles as $role)
            <option value="{{ $role }}" @selected($role === $selectedRole)>{{ \App\Domain\Commercial\ModuleCatalog::roleLabel($role) }}</option>
        @endforeach
    </select>
</label>
