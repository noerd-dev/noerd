@props([
    'field' => null,
    'name' => '',
    'label' => '',
    'readonly' => false,
    'live' => false,
    'required' => false,
])

{{--
    A yes/no setting on a settings page is a switch, never a checkbox: the settings theme
    renders `type: checkbox` as `<x-noerd::toggle>`, with the YAML `helpText` written out
    as the row's description instead of hiding it in a tooltip.
--}}

@php
    $name = $field['name'] ?? $name;
    $label = $field['label'] ?? $label;
    $readonly = (bool) ($field['readonly'] ?? $readonly);
    $live = $field['live'] ?? $live;
    $helpText = $field['helpText'] ?? null;
@endphp

<div>
    @if ($live)
        <x-noerd::toggle :id="$name" :label="__($label)" :description="filled($helpText) ? __($helpText) : null"
                         :disabled="$readonly" wire:model.live.debounce="{{ $name }}" />
    @else
        <x-noerd::toggle :id="$name" :label="__($label)" :description="filled($helpText) ? __($helpText) : null"
                         :disabled="$readonly" wire:model="{{ $name }}" />
    @endif

    <x-noerd::input-error :messages="$errors->get($name)" class="mt-2" />
</div>
