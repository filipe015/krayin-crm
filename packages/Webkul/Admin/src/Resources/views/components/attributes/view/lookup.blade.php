@php
    $lookUpEntity = app('Webkul\Attribute\Repositories\AttributeRepository')->getLookUpEntity($attribute->lookup_type, $value);
@endphp

<x-admin::form.control-group.controls.inline.lookup 
    ::name="'{{ $attribute->code }}'"
    ::value="{{ \Illuminate\Support\Js::from($lookUpEntity?->name ?? '') }}"
    :attribute="$attribute"
    position="left"
    :label="$attribute->name"
    ::errors="errors"
    :placeholder="$attribute->name"
    :url="$url"
    :allow-edit="$allowEdit"
    :value-label="$lookUpEntity?->name ?? '--'"
/>
