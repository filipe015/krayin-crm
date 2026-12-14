<?php

namespace Webkul\Automation\Helpers\Entity;

use Carbon\Carbon;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Automation\Repositories\WebhookRepository;
use Webkul\Automation\Services\WebhookService;
use Webkul\Automations\Support\RuleValidator;

abstract class AbstractEntity
{
    /**
     * Attribute repository instance.
     */
    protected AttributeRepository $attributeRepository;

    /**
     * Create a new repository instance.
     */
    public function __construct(
        protected WebhookService $webhookService,
        protected WebhookRepository $webhookRepository,
    ) {}

    /**
     * Listing of the entities.
     */
    abstract public function getEntity(mixed $entity);

    /**
     * Returns workflow actions.
     */
    abstract public function getActions();

    /**
     * Execute workflow actions.
     */
    abstract public function executeActions(mixed $workflow, mixed $entity): void;

    /**
     * Returns attributes for workflow conditions.
     */
    public function getConditions(): array
    {
        return $this->getAttributes($this->entityType);
    }

    /**
     * Get attributes for entity.
     */
    public function getAttributes(string $entityType, array $skipAttributes = ['textarea', 'image', 'file', 'address']): array
    {
        $attributes = [];

        foreach ($this->attributeRepository->findByField('entity_type', $entityType) as $attribute) {
            if (in_array($attribute->type, $skipAttributes)) {
                continue;
            }

            if ($attribute->lookup_type) {
                $options = [];
            } else {
                $options = $attribute->options;
            }

            $attributes[] = [
                'id' => $attribute->code,
                'type' => $attribute->type,
                'name' => $attribute->name,
                'lookup_type' => $attribute->lookup_type,
                'options' => $options,
            ];
        }

        return $attributes;
    }

    /**
     * Returns placeholders for email templates.
     */
    public function getEmailTemplatePlaceholders(array $entity): array
    {
        $menuItems = [];

        foreach ($this->getAttributes($this->entityType) as $attribute) {
            $menuItems[] = [
                'text' => $attribute['name'],
                'value' => '{%'.$this->entityType.'.'.$attribute['id'].'%}',
            ];
        }

        return [
            'text' => $entity['name'],
            'menu' => $menuItems,
        ];
    }

    /**
     * Placeholder values are written as HTML (an e-mail body) unless another context is asked for.
     */
    public const CONTEXT_HTML = 'html';

    /** Plain text: an e-mail subject, or a value that is encoded later as a whole (json_encode, http_build_query). */
    public const CONTEXT_TEXT = 'text';

    /** Inside a JSON string literal of a template written by hand ("name": "{%leads.title%}"). */
    public const CONTEXT_JSON = 'json';

    /** A part of a URL (path or query). */
    public const CONTEXT_URL = 'url';

    /** An HTTP header value (no line breaks). */
    public const CONTEXT_HEADER = 'header';

    /**
     * Replace placeholders with values, each value encoded for the place it lands in
     * (a CRM value must never become markup in an e-mail or structure in a webhook).
     */
    public function replacePlaceholders(mixed $entity, string $content, string $context = self::CONTEXT_HTML): string
    {
        foreach ($this->getAttributes($this->entityType, []) as $attribute) {
            $value = '';

            switch ($attribute['type']) {
                case 'price':
                    $value = core()->formatBasePrice($entity->{$attribute['id']});

                    break;

                case 'boolean':
                    $value = $entity->{$attribute['id']} ? trans('admin::app.common.yes') : trans('admin::app.common.no');

                    break;

                case 'select':
                case 'radio':
                case 'lookup':
                    if ($attribute['lookup_type']) {
                        $option = $this->attributeRepository->getLookUpEntity($attribute['lookup_type'], $entity->{$attribute['id']});
                    } else {
                        $option = $attribute['options']->where('id', $entity->{$attribute['id']})->first();
                    }

                    $value = $option ? $option->name : '';

                    break;

                case 'multiselect':
                case 'checkbox':
                    if ($attribute['lookup_type']) {
                        $options = $this->attributeRepository->getLookUpEntity($attribute['lookup_type'], explode(',', $entity->{$attribute['id']}));
                    } else {
                        $options = $attribute['options']->whereIn('id', explode(',', $entity->{$attribute['id']}));
                    }

                    $optionsLabels = [];

                    foreach ($options as $key => $option) {
                        $optionsLabels[] = $option->name;
                    }

                    $value = implode(', ', $optionsLabels);

                    break;

                case 'email':
                case 'phone':
                    if (! is_array($entity->{$attribute['id']})) {
                        break;
                    }

                    $optionsLabels = [];

                    foreach ($entity->{$attribute['id']} as $item) {
                        $optionsLabels[] = $item['value'].' ('.$item['label'].')';
                    }

                    $value = implode(', ', $optionsLabels);

                    break;

                case 'address':
                    if (! $entity->{$attribute['id']} || ! count(array_filter($entity->{$attribute['id']}))) {
                        break;
                    }

                    $lines = [
                        $entity->{$attribute['id']}['address'],
                        $entity->{$attribute['id']}['postcode'].'  '.$entity->{$attribute['id']}['city'],
                        core()->state_name($entity->{$attribute['id']}['state']),
                        core()->country_name($entity->{$attribute['id']}['country']),
                    ];

                    // The line breaks are markup of our own: only the address parts are escaped.
                    $content = $this->replacePlaceholder($content, $attribute['id'], $context === self::CONTEXT_HTML
                        ? implode('<br>', array_map(fn ($line) => e((string) $line), $lines)).'<br>'
                        : $this->encodePlaceholderValue(implode(', ', array_map('strval', $lines)), $context));

                    continue 2;

                case 'date':
                    if ($entity->{$attribute['id']}) {
                        $value = ! is_object($entity->{$attribute['id']})
                            ? Carbon::parse($entity->{$attribute['id']})
                            : $entity->{$attribute['id']}->format('D M d, Y');
                    } else {
                        $value = 'N/A';
                    }

                    break;

                case 'datetime':
                    if ($entity->{$attribute['id']}) {
                        $value = ! is_object($entity->{$attribute['id']})
                            ? Carbon::parse($entity->{$attribute['id']})
                            : $entity->{$attribute['id']}->format('D M d, Y H:i A');
                    } else {
                        $value = 'N/A';
                    }

                    break;

                default:
                    $value = $entity->{$attribute['id']};

                    break;
            }

            $content = $this->replacePlaceholder($content, $attribute['id'], $this->encodePlaceholderValue((string) $value, $context));
        }

        return $content;
    }

    /**
     * Put an already encoded value in place of {%entity.code%} (with or without spaces).
     */
    protected function replacePlaceholder(string $content, string $code, string $encoded): string
    {
        return strtr($content, [
            '{%'.$this->entityType.'.'.$code.'%}' => $encoded,
            '{% '.$this->entityType.'.'.$code.' %}' => $encoded,
        ]);
    }

    /**
     * Encode a raw value for the context it is written into.
     */
    protected function encodePlaceholderValue(string $value, string $context): string
    {
        return match ($context) {
            self::CONTEXT_HTML => e($value),
            self::CONTEXT_JSON => substr((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1),
            self::CONTEXT_URL => rawurlencode($value),
            self::CONTEXT_HEADER => trim(preg_replace('/[\r\n\0]+/', ' ', $value)),
            default => $value,
        };
    }

    /**
     * Replace placeholders in every string (keys and values) of a decoded structure, as plain text:
     * the structure is encoded as a whole afterwards, which escapes whatever the values contain.
     */
    protected function replacePlaceholdersIn(mixed $entity, mixed $data, string $context = self::CONTEXT_TEXT): mixed
    {
        if (is_string($data)) {
            return $this->replacePlaceholders($entity, $data, $context);
        }

        if (! is_array($data)) {
            return $data;
        }

        $result = [];

        foreach ($data as $key => $item) {
            $key = is_string($key) ? $this->replacePlaceholders($entity, $key, $context) : $key;

            $result[$key] = $this->replacePlaceholdersIn($entity, $item, $context);
        }

        return $result;
    }

    /**
     * Trigger webhook.
     *
     * @return void
     */
    public function triggerWebhook(int $webhookId, mixed $entity)
    {
        $webhook = $this->webhookRepository->findOrFail($webhookId);

        // A payload typed as raw JSON is a string template: its placeholders sit inside JSON string
        // literals, so values are JSON-escaped there. Everything else is a decoded structure whose
        // placeholders are resolved first and encoded as a whole by json_encode / http_build_query.
        $payload = is_string($webhook->payload)
            ? $this->replacePlaceholders($entity, $webhook->payload, $webhook->raw_payload_type === 'json' ? self::CONTEXT_JSON : self::CONTEXT_TEXT)
            : $this->replacePlaceholdersIn($entity, $webhook->payload);

        $endPoint = $this->replacePlaceholders($entity, (string) $webhook->end_point, self::CONTEXT_URL);

        // Checked again here: a placeholder could have changed the host, and DNS may have changed since the save.
        if (! RuleValidator::safeUrl($endPoint)) {
            return;
        }

        $payload = [
            'method' => $webhook->method,
            'query_params' => json_encode($this->replacePlaceholdersIn($entity, $webhook->query_params)),
            'end_point' => $endPoint,
            'payload' => json_encode($payload),
            'headers' => json_encode($this->replacePlaceholdersIn($entity, $webhook->headers, self::CONTEXT_HEADER)),
        ];

        $this->webhookService->triggerWebhook($payload);
    }
}
