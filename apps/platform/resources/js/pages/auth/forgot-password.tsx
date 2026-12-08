import { Form, Head } from '@inertiajs/react';
import { Smartphone } from 'lucide-react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { code } from '@/routes/password';

export default function ForgotPassword() {
    return (
        <>
            <Head title="Forgot password" />

            <Form {...code.form()} className="flex flex-col gap-6">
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
                                autoFocus
                                autoComplete="tel"
                                inputMode="tel"
                                placeholder="0772 123 456"
                            />
                            <InputError message={errors.phone} />
                        </div>

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                            data-test="send-reset-code-button"
                        >
                            {processing && <Spinner />}
                            Send me a code
                        </Button>

                        <div className="text-center text-sm text-muted-foreground">
                            Remembered it?{' '}
                            <TextLink href={login()}>Log in</TextLink>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}

ForgotPassword.layout = {
    title: 'Forgot your password?',
    description:
        'Enter your phone number and we will send a code by WhatsApp or SMS',
};
