import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { Dices } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import employees from '@/routes/business/employees';

const PIN_LENGTH = 4;

/**
 * A till PIN (EMP-03): four large boxes that take digits only, and a button
 * that asks the server for a free PIN that follows the rules. The server
 * checks the PIN again when it is saved (SetPin).
 */
export function PinField({
    id,
    value,
    onChange,
    error,
    autoFocus = false,
}: {
    id: string;
    value: string;
    onChange: (pin: string) => void;
    error?: string;
    autoFocus?: boolean;
}) {
    const { t } = useTrans();
    const [suggesting, setSuggesting] = useState(false);

    const suggest = async (): Promise<void> => {
        setSuggesting(true);

        try {
            const response = await fetch(employees.pinSuggestion.url(), {
                headers: { Accept: 'application/json' },
            });

            if (response.ok) {
                const body = (await response.json()) as { pin: string };
                onChange(body.pin);
            }
        } finally {
            setSuggesting(false);
        }
    };

    return (
        <div className="grid gap-3">
            <Label htmlFor={id}>{t('backoffice.employees.pin')}</Label>
            <div className="flex flex-wrap items-center gap-4">
                <InputOTP
                    id={id}
                    maxLength={PIN_LENGTH}
                    pattern={REGEXP_ONLY_DIGITS}
                    inputMode="numeric"
                    autoComplete="off"
                    autoFocus={autoFocus}
                    value={value}
                    onChange={onChange}
                >
                    <InputOTPGroup className="gap-3">
                        {Array.from({ length: PIN_LENGTH }, (_, index) => (
                            <InputOTPSlot
                                key={index}
                                index={index}
                                className="size-14 rounded-md border text-2xl font-semibold tabular-nums first:rounded-md last:rounded-md"
                            />
                        ))}
                    </InputOTPGroup>
                </InputOTP>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => void suggest()}
                    disabled={suggesting}
                    data-test="suggest-pin"
                >
                    {suggesting ? <Spinner /> : <Dices />}
                    {t('backoffice.employees.suggest_pin')}
                </Button>
            </div>
            <p className="text-sm text-muted-foreground">
                {t('backoffice.employees.pin_rules')}
            </p>
            <InputError message={error} />
        </div>
    );
}
