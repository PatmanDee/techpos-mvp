import InputError from '@/components/input-error';
import { CalendarDays, Hourglass } from 'lucide-react';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';

/** A plan the operator can choose (ADR 0016). Prices are USD strings. */
export type PlanOption = {
    id: string;
    key: string;
    name: string;
    price: string;
    modules: string[];
    max_shops: number | null;
    max_devices: number | null;
    max_staff: number | null;
};

export type AddOnOption = {
    key: string;
    price: string | null;
    price_unit: string | null;
};

export type LicenceValue = {
    plan_id: string;
    add_ons: string[];
    starts_on: string;
    ends_on: string;
    grace_days: string;
    is_trial: boolean;
};

export function planLabel(
    t: (key: string, replace?: Record<string, string | number>) => string,
    plan: PlanOption,
): string {
    return t('admin.licence.plan_option', {
        name: plan.name,
        price: plan.price,
    });
}

export function addOnLabel(
    t: (key: string, replace?: Record<string, string | number>) => string,
    addOn: AddOnOption,
): string {
    return t('admin.licence.add_on_option', {
        name: t(`admin.modules.${addOn.key}`),
        price: addOn.price ?? '0.00',
        unit: t(`admin.price_units.${addOn.price_unit ?? 'business'}`),
    });
}

/**
 * The licence an operator sets when adding a client: plan, add-ons, dates,
 * grace days and whether it is a trial (ADR 0016).
 */
export function LicenceFields({
    plans,
    addOns,
    value,
    errors,
    onChange,
}: {
    plans: PlanOption[];
    addOns: AddOnOption[];
    value: LicenceValue;
    errors: Record<string, string | undefined>;
    onChange: <K extends keyof LicenceValue>(
        key: K,
        value: LicenceValue[K],
    ) => void;
}) {
    const { t } = useTrans();

    const toggleAddOn = (key: string, on: boolean): void =>
        onChange(
            'add_ons',
            on
                ? [...value.add_ons, key]
                : value.add_ons.filter((addOn) => addOn !== key),
        );

    return (
        <div className="space-y-6">
            <div className="grid gap-2">
                <Label htmlFor="plan_id">{t('admin.licence.plan')}</Label>
                <Select
                    value={value.plan_id}
                    onValueChange={(plan) => onChange('plan_id', plan)}
                >
                    <SelectTrigger id="plan_id" className="w-full sm:w-96">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {plans.map((plan) => (
                            <SelectItem key={plan.id} value={plan.id}>
                                {planLabel(t, plan)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <InputError message={errors.plan_id} />
            </div>

            <fieldset className="grid gap-3">
                <legend className="mb-2 text-sm font-medium">
                    {t('admin.licence.add_ons')}
                </legend>
                {addOns.map((addOn) => (
                    <div key={addOn.key} className="flex items-center gap-3">
                        <Checkbox
                            id={`add-on-${addOn.key}`}
                            checked={value.add_ons.includes(addOn.key)}
                            onCheckedChange={(checked) =>
                                toggleAddOn(addOn.key, checked === true)
                            }
                        />
                        <Label htmlFor={`add-on-${addOn.key}`}>
                            {addOnLabel(t, addOn)}
                        </Label>
                    </div>
                ))}
                <InputError
                    message={
                        errors.add_ons ??
                        Object.entries(errors).find(([key]) =>
                            key.startsWith('add_ons.'),
                        )?.[1]
                    }
                />
            </fieldset>

            <div className="grid gap-6 sm:grid-cols-3">
                <div className="grid gap-2">
                    <Label htmlFor="starts_on">
                        {t('admin.licence.starts_on')}
                    </Label>
                    <Input
                        icon={CalendarDays}
                        id="starts_on"
                        type="date"
                        value={value.starts_on}
                        onChange={(e) => onChange('starts_on', e.target.value)}
                    />
                    <InputError message={errors.starts_on} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="ends_on">
                        {t('admin.licence.ends_on')}
                    </Label>
                    <Input
                        icon={CalendarDays}
                        id="ends_on"
                        type="date"
                        value={value.ends_on}
                        onChange={(e) => onChange('ends_on', e.target.value)}
                    />
                    <p className="text-xs text-muted-foreground">
                        {t('admin.licence.ends_on_hint')}
                    </p>
                    <InputError message={errors.ends_on} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="grace_days">
                        {t('admin.licence.grace_days')}
                    </Label>
                    <Input
                        icon={Hourglass}
                        id="grace_days"
                        type="number"
                        min={0}
                        max={90}
                        inputMode="numeric"
                        className="w-28"
                        value={value.grace_days}
                        onChange={(e) => onChange('grace_days', e.target.value)}
                    />
                    <InputError message={errors.grace_days} />
                </div>
            </div>

            <div className="flex items-center gap-3">
                <Checkbox
                    id="is_trial"
                    checked={value.is_trial}
                    onCheckedChange={(checked) =>
                        onChange('is_trial', checked === true)
                    }
                />
                <Label htmlFor="is_trial">{t('admin.licence.is_trial')}</Label>
            </div>
        </div>
    );
}
