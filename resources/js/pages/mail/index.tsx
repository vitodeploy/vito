import { Fragment } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import { LoaderCircleIcon, SendIcon, TriangleAlertIcon } from 'lucide-react';
import AdminLayout from '@/layouts/admin/layout';
import Container from '@/components/container';
import Heading from '@/components/heading';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardRow } from '@/components/ui/card';
import { Separator } from '@/components/ui/separator';
import { useDialog } from '@/hooks/use-dialog';
import { SharedData } from '@/types';
import { MailEnvironment, MailError, MailProvider } from '@/types/mail-provider';

type Page = SharedData & {
  providers: MailProvider[];
  active: string;
  unavailable: string | null;
  environment: MailEnvironment;
};

function MailErrorAlert({ title, error }: { title: string; error: MailError }) {
  return (
    <Alert variant="destructive">
      <TriangleAlertIcon />
      <AlertTitle>{title}</AlertTitle>
      <AlertDescription className="min-w-0">
        <p className="break-words whitespace-pre-wrap">{error.message}</p>
        <p className="font-mono text-xs break-all">{error.exception}</p>
        <pre className="bg-background text-foreground mt-2 max-h-80 w-full overflow-auto rounded-md border p-3 font-mono text-xs break-all whitespace-pre-wrap">
          {error.trace}
        </pre>
      </AlertDescription>
    </Alert>
  );
}

function ProviderRow({ provider, active, environment }: { provider: MailProvider; active: boolean; environment: MailEnvironment }) {
  const dialog = useDialog();
  const configurable = provider.form.some((field) => field.type !== 'alert' && field.type !== 'guide');

  return (
    <>
      <CardRow className="flex-wrap gap-4">
        <div className="flex min-w-0 flex-col gap-1">
          <div className="flex flex-wrap items-center gap-2">
            <span>{provider.label}</span>
            {active && <Badge variant="success">Active</Badge>}
            {!provider.configured && <Badge variant="gray">Not configured</Badge>}
          </div>
          {provider.id === 'smtp' && (
            <div className="text-muted-foreground text-sm break-words">
              <p>
                Mailer: {environment.mailer}
                {environment.host && ` · Host: ${environment.host}`}
                {environment.port && ` · Port: ${environment.port}`} · From: {environment.from}
              </p>
              <p>These values come from the environment and cannot be changed here.</p>
            </div>
          )}
        </div>
        <div className="flex items-center gap-2">
          {configurable && (
            <Button variant="outline" onClick={() => dialog.mailProviderEdit.open({ provider })}>
              Configure
            </Button>
          )}
          {provider.configured && !active && (
            <Button
              variant="outline"
              onClick={() =>
                dialog.confirm.open({
                  title: `Make ${provider.label} active`,
                  description: `All outgoing mail will be sent through ${provider.label}.`,
                  confirmLabel: 'Make active',
                  method: 'post',
                  url: `/admin/mail/${encodeURIComponent(provider.id)}/activate`,
                })
              }
            >
              Make active
            </Button>
          )}
        </div>
      </CardRow>
      {provider.error && (
        <div className="px-4 pb-4">
          <MailErrorAlert title={`${provider.label} could not be loaded`} error={provider.error} />
        </div>
      )}
    </>
  );
}

export default function Mail() {
  const { providers, active, unavailable, environment, flash } = usePage<Page>().props;
  const testForm = useForm({});
  const smtpForm = useForm({});
  const mailError = (flash?.data as { mail_error?: MailError } | null | undefined)?.mail_error;

  return (
    <AdminLayout>
      <Head title="Mail" />

      <Container className="max-w-5xl">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <Heading title="Mail" description="Choose how this Vito instance sends its emails" />
          <Button disabled={testForm.processing} onClick={() => testForm.post('/admin/mail/test', { preserveScroll: true })}>
            {testForm.processing ? <LoaderCircleIcon className="animate-spin" /> : <SendIcon />}
            Send test email
          </Button>
        </div>

        {mailError && <MailErrorAlert title="The mail provider reported an error" error={mailError} />}

        {unavailable && (
          <Alert>
            <TriangleAlertIcon className="text-warning!" />
            <AlertTitle>The selected mail provider is unavailable</AlertTitle>
            <AlertDescription>
              <p>
                The provider "{unavailable}" is not installed or enabled. Mail is being sent through SMTP. Enable its plugin to use it again, or keep
                using SMTP.
              </p>
              <Button
                variant="outline"
                size="sm"
                className="mt-2"
                disabled={smtpForm.processing}
                onClick={() => smtpForm.post('/admin/mail/smtp/activate', { preserveScroll: true })}
              >
                {smtpForm.processing && <LoaderCircleIcon className="animate-spin" />}
                Keep using SMTP
              </Button>
            </AlertDescription>
          </Alert>
        )}

        <Card>
          <CardContent>
            {providers.map((provider, index) => (
              <Fragment key={provider.id}>
                {index > 0 && <Separator />}
                <ProviderRow provider={provider} active={provider.id === active} environment={environment} />
              </Fragment>
            ))}
          </CardContent>
        </Card>
      </Container>
    </AdminLayout>
  );
}
