(function() {
    {{-- Serialize the rendered form HTML as a safe JS string literal (never a raw template literal). --}}
    document.write({!! \Illuminate\Support\Js::from(view('web_form::settings.web-forms.preview', compact('webForm'))->render()) !!});
})();