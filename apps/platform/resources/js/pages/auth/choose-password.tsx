import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { update } from '@/routes/password/choose';

/**
 * ADR 0015: the first thing a new client sees after signing in with the
 * password ZimOrbit gave them.
 */
export default function ChoosePassword() {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('backoffice.choose_password.title')} />

            <Form
                {...update.form()}
                resetOnError
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="password">
                                {t('backoffice.choose_password.new')}
                            </Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                required
                                autoFocus
                                autoComplete="new-password"
                            />
                            <InputError message={errors.password} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password_confirmation">
                                {t('backoffice.choose_password.confirm')}
                            </Label>
                            <PasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                required
                                autoComplete="new-password"
                            />
                        </div>

                        <Button
                            type="submit"
                            disabled={processing}
                            data-test="choose-password"
                        >
                            {processing && <Spinner />}
                            {t('backoffice.choose_password.save')}
                        </Button>
                    </>
                )}
            </Form>
        </>
    );
}

ChoosePassword.layout = {
    title: 'backoffice.choose_password.title',
    description: 'backoffice.choose_password.description',
};
