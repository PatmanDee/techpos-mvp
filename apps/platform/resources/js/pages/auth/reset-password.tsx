import { Form, Head } from '@inertiajs/react';
import { KeyRound, Smartphone } from 'lucide-react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { request, update } from '@/routes/password';

type Props = {
    phone: string | null;
    passwordRules?: string;
};

export default function ResetPassword({ phone, passwordRules }: Props) {
    return (
        <>
            <Head title="Reset password" />

            <p className="text-center text-sm text-muted-foreground">
                If that number has an account, we sent it a 6-digit code. It is
                valid for 10 minutes.
            </p>

            <Form
                {...update.form()}
                resetOnError={['code']}
                resetOnSuccess={['password', 'password_confirmation']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="phone">Phone number</Label>
                            <Input
                                icon={Smartphone}
                                id="phone"
                                type="tel"
                                name="phone"
                                required
                                defaultValue={phone ?? ''}
                                autoComplete="tel"
                                inputMode="tel"
                                placeholder="0772 123 456"
                            />
                            <InputError message={errors.phone} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="code">Code</Label>
                            <Input
                                icon={KeyRound}
                                id="code"
                                name="code"
                                required
                                autoFocus
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                maxLength={6}
                                pattern="[0-9]{6}"
                                placeholder="123456"
                            />
                            <InputError message={errors.code} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password">New password</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                required
                                autoComplete="new-password"
                                placeholder="New password"
                                passwordrules={passwordRules}
                            />
                            <InputError message={errors.password} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password_confirmation">
                                Confirm new password
                            </Label>
                            <PasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                required
                                autoComplete="new-password"
                                placeholder="Confirm new password"
                                passwordrules={passwordRules}
                            />
                            <InputError
                                message={errors.password_confirmation}
                            />
                        </div>

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                            data-test="reset-password-button"
                        >
                            {processing && <Spinner />}
                            Change password
                        </Button>

                        <div className="text-center text-sm text-muted-foreground">
                            No code?{' '}
                            <TextLink href={request()}>Send it again</TextLink>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}

ResetPassword.layout = {
    title: 'Choose a new password',
    description: 'Enter the code we sent you and your new password',
};
