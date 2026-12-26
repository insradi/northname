@props(['name', 'label', 'type' => 'text', 'autocomplete' => null, 'hint' => null, 'wide' => false, 'model' => 'contact'])

{{-- One text field of the checkout form, bound to <model>.<name> on the Livewire component. --}}
@php($id = $model.'-'.$name)
<div @class(['field', 'wide' => $wide])>
    <label for="{{ $id }}">{{ $label }}</label>
    <input id="{{ $id }}" type="{{ $type }}" wire:model="{{ $model }}.{{ $name }}"
        @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
        @error($model.'.'.$name) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
    @if ($hint)
        <p class="fine">{{ $hint }}</p>
    @endif
    @error($model.'.'.$name)
        <p class="error" id="{{ $id }}-error">{{ $message }}</p>
    @enderror
</div>
