<?php

namespace App\Livewire\Hooks;

use Livewire\ComponentHook;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Livewire unset()s a typed public property when the client sends null (or '') and the type rejects it; the next
 * read then throws "must not be accessed before initialization" (a 500). After each such update, put back the
 * type's empty value (an int/float keeps its previous value).
 */
class KeepTypedProperties extends ComponentHook
{
    public function update($property, $fullPath, $newValue)
    {
        if (str_contains($fullPath, '.') || ! property_exists($this->component, $property)) {
            return null;
        }

        $reflection = new ReflectionProperty($this->component, $property);
        $type = $reflection->getType();
        if (! $type instanceof ReflectionNamedType || $type->allowsNull()) {
            return null;
        }

        $previous = $reflection->isInitialized($this->component) ? $reflection->getValue($this->component) : null;

        return function () use ($reflection, $type, $previous) {
            if ($reflection->isInitialized($this->component)) {
                return;
            }

            $value = match ($type->getName()) {
                'string' => '',
                'array' => [],
                'bool' => false,
                'int', 'float' => $previous ?? 0,
                default => $previous, // no safe empty value: the previous value, which fits the type
            };

            if ($value !== null) {
                $reflection->setValue($this->component, $value);
            }
        };
    }
}
