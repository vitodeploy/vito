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

function environmentWarnings(environment: MailEnvironment, smtpInUse: boolean, activeLabel: string): string[] {
  const warnings: string[] = [];
  const scope = smtpInUse
    ? 'SMTP is the active provider, so emails are not being delivered.'
    : `${activeLabel} is sending your emails, so this only matters if Vito falls back to SMTP.`;

  if (!environment.mailer_usable) {
    warnings.push(
      `MAIL_MAILER is set to "${environment.mailer ?? ''}", which is not a mailer the SMTP option can use, so it cannot send emails. ${scope} Set MAIL_MAILER=smtp in the environment to send over SMTP.`,
    );
  }

  if (['log', 'array'].includes(environment.mailer)) {
    warnings.push(
      `MAIL_MAILER is set to "${environment.mailer}", so the SMTP option ${
        environment.mailer === 'log' ? 'writes emails to the application log' : 'discards emails'
      } instead of sending them. ${scope} Set MAIL_MAILER=smtp in the environment to send over SMTP.`,
    );
  }

  if (environment.mailer === 'smtp' && !environment.host) {
    warnings.push(`MAIL_HOST is not set, so the SMTP option cannot send emails. ${scope}`);
  }

  if (!/^[^@\s]+@[^@\s]+\.[^@\s.]+$/.test(environment.from ?? '') || /@example\.com$/i.test(environment.from)) {
    warnings.push(
      `MAIL_FROM_ADDRESS is ${environment.from ? `set to "${environment.from}", which is not a real email address` : 'not set'}. Mail providers usually reject emails from an address they do not know.`,
    );
  }

  return warnings;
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
                {environment.port && ` · Port: ${environment.port}`}
              </p>
              <p>These values come from the environment and cannot be changed here.</p>
            </div>
          )}
        </div>
        {(configurable || (provider.configured && !active)) && (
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
        )}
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
  const { providers, active, unavailable, environment, flash, auth } = usePage<Page>().props;
  const activeLabel = providers.find((provider) => provider.id === active)?.label ?? active;
  const warnings = environmentWarnings(environment, active === 'smtp', activeLabel);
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

        {warnings.length > 0 && (
          <Alert>
            <TriangleAlertIcon className="text-warning!" />
            <AlertTitle>Check the mail settings in the environment</AlertTitle>
            <AlertDescription>
              {warnings.map((warning) => (
                <p key={warning}>{warning}</p>
              ))}
            </AlertDescription>
          </Alert>
        )}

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
            <dl className="grid gap-4 p-4 text-sm sm:grid-cols-3">
              <div className="flex min-w-0 flex-col gap-1">
                <dt className="text-muted-foreground">Sent through</dt>
                <dd className="break-words">{activeLabel}</dd>
              </div>
              <div className="flex min-w-0 flex-col gap-1">
                <dt className="text-muted-foreground">From</dt>
                <dd className="break-words">{environment.from_name ? `${environment.from_name} <${environment.from}>` : environment.from}</dd>
              </div>
              <div className="flex min-w-0 flex-col gap-1">
                <dt className="text-muted-foreground">Test email goes to</dt>
                <dd className="break-words">{auth.user.email}</dd>
              </div>
            </dl>
          </CardContent>
        </Card>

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
