<?php

namespace Webkul\WebForm\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\View\View;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\WebForm\Http\Requests\WebForm;
use Webkul\WebForm\Repositories\WebFormRepository;

class WebFormController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected AttributeRepository $attributeRepository,
        protected WebFormRepository $webFormRepository,
        protected PersonRepository $personRepository,
        protected LeadRepository $leadRepository,
        protected PipelineRepository $pipelineRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
    ) {}

    /**
     * Remove the specified email template from storage.
     */
    public function formJS(string $formId): Response
    {
        $webForm = $this->webFormRepository->findOneByField('form_id', $formId);

        return response()->view('web_form::settings.web-forms.embed', compact('webForm'))
            ->header('Content-Type', 'text/javascript');
    }

    /**
     * Remove the specified email template from storage.
     */
    public function formStore(int $id): JsonResponse
    {
        $webForm = $this->webFormRepository->findOrFail($id);

        /**
         * Only accept the fields this web form actually declares (plus the
         * person's identity fields). Anything else sent by the anonymous
         * visitor (user_id, organization_id, closed_at, products, id, ...)
         * is discarded before it reaches validation or mass assignment.
         */
        $leadsInput = $this->filterFormInput($webForm, 'leads', request('leads'));

        $personsInput = $this->filterFormInput($webForm, 'persons', request('persons'), [
            'name',
            'emails',
            'contact_numbers',
        ]);

        request()->merge([
            'leads' => $leadsInput,
            'persons' => $personsInput,
        ]);

        $person = null;

        $email = request('persons.emails.0.value');
        $phone = request('persons.contact_numbers.0.value');

        if ($email) {
            $person = $this->personRepository
                ->getModel()
                ->where('emails', 'like', '%'.$email.'%')
                ->first();
        }

        if (! $person && $phone) {
            $person = $this->personRepository
                ->getModel()
                ->where('contact_numbers', 'like', '%'.$phone.'%')
                ->first();
        }

        if ($person) {
            $personsInput['id'] = $person->id;

            request()->merge(['persons' => $personsInput]);
        }

        app(WebForm::class);

        if ($webForm->create_lead) {
            request()->request->add(['entity_type' => 'leads']);

            Event::dispatch('lead.create.before');

            $data = $leadsInput;

            $data['entity_type'] = 'leads';

            $data['person'] = $personsInput;

            $data['status'] = 1;

            $pipeline = $this->pipelineRepository->getDefaultPipeline();

            $stage = $pipeline->stages()->first();

            $data['lead_pipeline_id'] = $pipeline->id;

            $data['lead_pipeline_stage_id'] = $stage->id;

            $data['title'] = ($leadsInput['title'] ?? null) ?: 'Lead From Web Form';

            $data['lead_value'] = ($leadsInput['lead_value'] ?? null) ?: 0;

            if (empty($leadsInput['lead_source_id'])) {
                $source = $this->sourceRepository->findOneByField('name', 'Web Form');

                if (! $source) {
                    $source = $this->sourceRepository->first();
                }

                $data['lead_source_id'] = $source->id;
            }

            $data['lead_type_id'] = ($leadsInput['lead_type_id'] ?? null) ?: $this->typeRepository->first()->id;

            $lead = $this->leadRepository->create($data);

            Event::dispatch('lead.create.after', $lead);
        } else {
            if (! $person) {
                Event::dispatch('contacts.person.create.before');

                $data = $personsInput;

                request()->request->add(['entity_type' => 'persons']);

                $data['entity_type'] = 'persons';

                $person = $this->personRepository->create($data);

                Event::dispatch('contacts.person.create.after', $person);
            }
        }

        if ($webForm->submit_success_action == 'message') {
            return response()->json([
                'message' => $webForm->submit_success_content,
            ], 200);
        } else {
            return response()->json([
                'redirect' => $webForm->submit_success_content,
            ], 301);
        }
    }

    /**
     * Keep only the keys of the submitted entity data that correspond to an
     * attribute declared on the given web form (for that entity type), plus
     * any explicitly allowed extra keys.
     */
    protected function filterFormInput($webForm, string $entityType, $input, array $extraAllowed = []): array
    {
        if (! is_array($input)) {
            return [];
        }

        $allowed = $webForm->attributes()
            ->with('attribute')
            ->get()
            ->pluck('attribute')
            ->filter(fn ($attribute) => $attribute && $attribute->entity_type === $entityType)
            ->pluck('code')
            ->merge($extraAllowed)
            ->unique()
            ->all();

        return array_intersect_key($input, array_flip($allowed));
    }

    /**
     * Remove the specified email template from storage.
     */
    public function preview(string $id): View
    {
        $webForm = $this->webFormRepository->findOneByField('form_id', $id);

        if (is_null($webForm)) {
            abort(404);
        }

        return view('web_form::settings.web-forms.preview', compact('webForm'));
    }

    /**
     * Preview the web form from datagrid.
     */
    public function view(int $id): View
    {
        $webForm = $this->webFormRepository->findOneByField('id', $id);

        request()->merge(['id' => $webForm->form_id]);

        if (is_null($webForm)) {
            abort(404);
        }

        return view('web_form::settings.web-forms.preview', compact('webForm'));
    }
}
