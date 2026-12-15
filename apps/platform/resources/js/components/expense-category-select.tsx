import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';

export type ExpenseCategoryOption = { value: string; label: string };

/** EXP-01, ADR 0035: the fixed list of what an expense can be for. */
export function ExpenseCategorySelect({
    id,
    value,
    categories,
    invalid,
    onChange,
}: {
    id: string;
    value: string;
    categories: ExpenseCategoryOption[];
    invalid: boolean;
    onChange: (value: string) => void;
}) {
    const { t } = useTrans();

    return (
        <Select value={value} onValueChange={onChange}>
            <SelectTrigger
                id={id}
                className="w-full"
                aria-invalid={invalid}
                data-test={id}
            >
                <SelectValue
                    placeholder={t('backoffice.expenses.form.choose')}
                />
            </SelectTrigger>
            <SelectContent>
                {categories.map((category) => (
                    <SelectItem key={category.value} value={category.value}>
                        {category.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
