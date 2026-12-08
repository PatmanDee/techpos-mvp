import { Form, Head, Link } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { resend, store } from '@/routes/phone/verify';

type Props = {
    phone: string;
};

export default function VerifyPhone({ phone }: Props) {
    return (
        <>
            <Head title="Verify your phone number" />

            <p className="text-center text-sm text-muted-foreground">
                We sent a 6-digit code to{' '}
                <span className="font-medium text-foreground">{phone}</span> by
                WhatsApp or SMS. It is valid for 10 minutes.
            </p>

            <Form
                {...store.form()}
                resetOnError={['code']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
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

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                            data-test="verify-phone-button"
                        >
                            {processing && <Spinner />}
                            Verify phone number
                        </Button>
                    </>
                )}
            </Form>

            <Form {...resend.form()} className="text-center">
                {({ processing, errors }) => (
                    <>
                        <Button
                            type="submit"
                            variant="link"
                            disabled={processing}
                            data-test="resend-code-button"
                        >
                            Send a new code
                        </Button>
                        <InputError message={errors.code} />
                    </>
                )}
            </Form>

            <div className="text-center text-sm text-muted-foreground">
                Wrong number?{' '}
                <Link
                    href={logout()}
                    as="button"
                    className="cursor-pointer underline underline-offset-4"
                >
                    Log out
                </Link>
            </div>
        </>
    );
}

VerifyPhone.layout = {
    title: 'Verify your phone number',
    description: 'Enter the code we sent you to finish creating your account',
};
