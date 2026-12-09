<?php

namespace App\Http\Requests\Api\V1\Technician;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListOrdersRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 15;

    public const MAX_PER_PAGE = 50;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope' => ['sometimes', 'nullable', 'string', Rule::in(['waiting', 'completed', 'all'])],
            'period' => ['sometimes', 'nullable', 'string', Rule::in(['today', 'tomorrow', 'this_week', 'this_month'])],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    public function scope(): string
    {
        $scope = $this->validated('scope');

        return is_string($scope) && $scope !== '' ? $scope : 'all';
    }

    public function perPage(): int
    {
        $perPage = $this->validated('per_page');

        if ($perPage === null) {
            return self::DEFAULT_PER_PAGE;
        }

        return max(1, min(self::MAX_PER_PAGE, (int) $perPage));
    }
}
