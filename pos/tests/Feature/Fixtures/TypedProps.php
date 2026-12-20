<?php

namespace Tests\Feature\Fixtures;

use App\Enums\Role;
use Livewire\Component;

/** Test-only component with one non-nullable public property of every type KeepTypedProperties must handle. */
class TypedProps extends Component
{
    public int $count = 7;

    public float $ratio = 1.5;

    public bool $flag = true;

    public string $text = 'x';

    public array $list = ['a'];

    public Role $role = Role::Owner;

    public function render()
    {
        return '<div>{{ $count }} {{ $ratio }} {{ $text }} {{ $role->value }}</div>';
    }
}
