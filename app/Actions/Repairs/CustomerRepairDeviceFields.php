<?php

declare(strict_types=1);

namespace App\Actions\Repairs;

use App\Models\CustomerRepair;
use App\Services\Purchasing\Money;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Intake and later corrections share the same device-field rules: required model, fault, and
 * condition; optional IMEI keeps leading zeros; blank accessories become null.
 */
final class CustomerRepairDeviceFields
{
    /**
     * @param  array{
     *     phone_model?: mixed,
     *     imei?: mixed,
     *     reported_fault?: mixed,
     *     physical_condition?: mixed,
     *     accessories_received?: mixed,
     * }  $input
     * @return array{
     *     phone_model: string,
     *     imei: ?string,
     *     reported_fault: string,
     *     physical_condition: string,
     *     accessories_received: ?string,
     * }
     *
     * @throws ValidationException
     */
    public static function validate(array $input): array
    {
        $validated = Validator::make($input, [
            'phone_model' => ['required', 'string', 'max:'.CustomerRepair::MAX_MODEL_LENGTH],
            'imei' => ['nullable', 'string', 'max:'.CustomerRepair::MAX_IMEI_LENGTH],
            'reported_fault' => ['required', 'string', 'max:'.CustomerRepair::MAX_FAULT_LENGTH],
            'physical_condition' => ['required', 'string', 'max:'.CustomerRepair::MAX_CONDITION_LENGTH],
            'accessories_received' => ['nullable', 'string', 'max:'.CustomerRepair::MAX_ACCESSORIES_LENGTH],
        ], [], [
            'phone_model' => __('pos.repairs.fields.phone_model'),
            'imei' => __('pos.repairs.fields.imei'),
            'reported_fault' => __('pos.repairs.fields.reported_fault'),
            'physical_condition' => __('pos.repairs.fields.physical_condition'),
            'accessories_received' => __('pos.repairs.fields.accessories'),
        ])->validate();

        $phoneModel = Str::squish($validated['phone_model']);
        $fault = Str::squish($validated['reported_fault']);
        $condition = Str::squish($validated['physical_condition']);
        $accessories = Str::squish((string) ($validated['accessories_received'] ?? ''));
        $imei = self::normalizeOptionalImei((string) ($validated['imei'] ?? ''));

        if ($phoneModel === '') {
            throw ValidationException::withMessages(['phone_model' => __('pos.repairs.errors.phone_model_required')]);
        }

        if ($fault === '') {
            throw ValidationException::withMessages(['reported_fault' => __('pos.repairs.errors.fault_required')]);
        }

        if ($condition === '') {
            throw ValidationException::withMessages(['physical_condition' => __('pos.repairs.errors.condition_required')]);
        }

        return [
            'phone_model' => $phoneModel,
            'imei' => $imei,
            'reported_fault' => $fault,
            'physical_condition' => $condition,
            'accessories_received' => $accessories === '' ? null : $accessories,
        ];
    }

    /**
     * Keep leading zeros; map Arabic/Persian digits to Latin. Blank becomes null.
     */
    public static function normalizeOptionalImei(string $imei): ?string
    {
        $imei = Str::squish(Money::latinDigits($imei));

        return $imei === '' ? null : $imei;
    }
}
