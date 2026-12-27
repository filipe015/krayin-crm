<?php

namespace Webkul\Attribute\Repositories;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Webkul\Attribute\Contracts\Attribute;
use Webkul\Core\Eloquent\Repository;

class AttributeRepository extends Repository
{
    /**
     * Create a new repository instance.
     *
     * @return void
     */
    public function __construct(
        protected AttributeOptionRepository $attributeOptionRepository,
        Container $container
    ) {
        parent::__construct($container);
    }

    /**
     * Specify Model class name
     *
     * @return mixed
     */
    public function model()
    {
        return 'Webkul\Attribute\Contracts\Attribute';
    }

    /**
     * @return Attribute
     */
    public function create(array $data)
    {
        $options = isset($data['options']) ? $data['options'] : [];

        $attribute = $this->model->create($data);

        if (in_array($attribute->type, ['select', 'multiselect', 'checkbox']) && count($options)) {
            $sortOrder = 1;

            foreach ($options as $optionInputs) {
                $this->attributeOptionRepository->create(array_merge([
                    'sort_order' => $sortOrder++,
                ], Arr::only($optionInputs, ['name', 'sort_order']), [
                    'attribute_id' => $attribute->id,
                ]));
            }
        }

        return $attribute;
    }

    /**
     * @param  int  $id
     * @param  string  $attribute
     * @return Attribute
     */
    public function update(array $data, $id, $attribute = 'id')
    {
        $attribute = $this->find($id);

        $attribute->update($data);

        if (! in_array($attribute->type, ['select', 'multiselect', 'checkbox'])) {
            return $attribute;
        }

        if (! isset($data['options'])) {
            return $attribute;
        }

        foreach ($data['options'] as $optionId => $optionInputs) {
            $isNew = ($optionInputs['isNew'] ?? null) == 'true';

            // The option always belongs to this attribute: attribute_id never comes from the request.
            $fields = Arr::only($optionInputs, ['name', 'sort_order']);

            if ($isNew) {
                $this->attributeOptionRepository->create(array_merge($fields, [
                    'attribute_id' => $attribute->id,
                ]));

                continue;
            }

            // Existing options are only touched when they are this attribute's own.
            if (! $attribute->options()->whereKey($optionId)->exists()) {
                continue;
            }

            if (($optionInputs['isDelete'] ?? null) == 'true') {
                $this->attributeOptionRepository->delete($optionId);
            } else {
                $this->attributeOptionRepository->update($fields, $optionId);
            }
        }

        return $attribute;
    }

    /**
     * @param  string  $code
     * @return Attribute
     */
    public function getAttributeByCode($code)
    {
        static $attributes = [];

        if (array_key_exists($code, $attributes)) {
            return $attributes[$code];
        }

        return $attributes[$code] = $this->findOneByField('code', $code);
    }

    /**
     * @param  int  $lookup
     * @param  string  $query
     * @param  array  $columns
     * @return array
     */
    public function getLookUpOptions($lookup, $query = '', $columns = [])
    {
        $lookup = config('attribute_lookups.'.$lookup);

        if (! count($columns)) {
            $columns = [($lookup['value_column'] ?? 'id').' as id', ($lookup['label_column'] ?? 'name').' as name'];
        }

        if (Str::contains($lookup['repository'], 'UserRepository')) {
            $userRepository = app($lookup['repository'])->where('status', 1);

            $currentUser = auth()->guard('user')->user();

            if ($currentUser?->view_permission === 'group') {
                $query = urldecode($query);

                $userIds = bouncer()->getAuthorizedUserIds();

                return $userRepository
                    ->when($userIds !== null, fn ($queryBuilder) => $queryBuilder->whereIn('users.id', $userIds))
                    ->when(! empty($query), fn ($queryBuilder) => $queryBuilder->where('users.name', 'like', "%{$query}%"))
                    ->get();
            } elseif ($currentUser?->view_permission === 'individual') {
                return $userRepository->where('users.id', $currentUser->id)->get();
            }

            return $userRepository->where('users.name', 'like', '%'.urldecode($query).'%')->get();
        }

        if ($ownerColumn = $this->lookupOwnerColumn($lookup)) {
            return $this->ownerScopedLookupQuery($lookup, $ownerColumn)
                ->where($lookup['label_column'] ?? 'name', 'like', '%'.urldecode($query).'%')
                ->get($columns);
        }

        return app($lookup['repository'])->findWhere([
            [$lookup['label_column'] ?? 'name', 'like', '%'.urldecode($query).'%'],
        ], $columns);
    }

    /**
     * Lookups whose records have an owner (leads, persons, organizations): the "user_id" column the
     * logged user's view permission ("individual"/"group") is applied to. null = not owner-scoped.
     *
     * @param  array  $lookup
     */
    protected function lookupOwnerColumn($lookup): ?string
    {
        foreach ([
            'LeadRepository' => 'leads.user_id',
            'PersonRepository' => 'persons.user_id',
            'OrganizationRepository' => 'organizations.user_id',
        ] as $repository => $column) {
            if (Str::endsWith($lookup['repository'] ?? '', '\\'.$repository)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * A query on the lookup's model limited to the records the logged user may see. null from the
     * bouncer = no restriction; an empty list matches nothing.
     *
     * @param  array  $lookup
     * @return Builder
     */
    protected function ownerScopedLookupQuery($lookup, string $ownerColumn)
    {
        $query = app($lookup['repository'])->getModel()->newQuery();

        $userIds = bouncer()->getAuthorizedUserIds();

        if ($userIds !== null) {
            $query->whereIn($ownerColumn, $userIds);
        }

        return $query;
    }

    /**
     * @param  string  $lookup
     * @param  int|array  $entityId
     * @param  array  $columns
     * @return mixed
     */
    public function getLookUpEntity($lookup, $entityId = null, $columns = [])
    {
        if (! $entityId) {
            return;
        }

        $lookup = config('attribute_lookups.'.$lookup);

        if (! count($columns)) {
            $columns = [($lookup['value_column'] ?? 'id').' as id', ($lookup['label_column'] ?? 'name').' as name'];
        }

        if ($ownerColumn = $this->lookupOwnerColumn($lookup)) {
            $query = $this->ownerScopedLookupQuery($lookup, $ownerColumn);

            $keyName = $query->getModel()->getQualifiedKeyName();

            return is_array($entityId)
                ? $query->whereIn($keyName, $entityId)->get($columns)
                : $query->where($keyName, $entityId)->first($columns);
        }

        if (is_array($entityId)) {
            return app($lookup['repository'])->findWhereIn(
                'id',
                $entityId,
                $columns
            );
        } else {
            return app($lookup['repository'])->find($entityId, $columns);
        }
    }
}
