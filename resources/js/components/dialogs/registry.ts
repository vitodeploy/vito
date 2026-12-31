import type { ComponentType } from 'react';
import LogViewerDialog from './log-viewer-dialog';
import ConfirmationDialog from './confirmation-dialog';
import ConfirmPasswordDialog from './confirm-password-dialog';
import SetupGuideDialog from './setup-guide-dialog';
import StorageProviderEditDialog from '@/pages/storage-providers/components/edit-dialog';
import PluginLogsDialog from '@/pages/plugins/components/logs-dialog';
import WorkerLogsDialog from '@/pages/workers/components/logs-dialog';
import WorkerEnvDialog from '@/pages/workers/components/env-dialog';
import CronJobForm from '@/pages/cronjobs/components/form';
import WorkerForm from '@/pages/workers/components/form';
import ActivateServerSslDialog from '@/pages/server-ssls/components/activate-dialog';
import SourceControlEditDialog from '@/pages/source-controls/components/edit-dialog';
import DataRetentionDialog from '@/pages/monitoring/components/data-retention-dialog';
import CreateDatabaseDialog from '@/pages/databases/components/create-database';
import CreateDatabaseUserDialog from '@/pages/database-users/components/create-database-user';
import EditDatabaseUserDialog from '@/pages/database-users/components/edit-database-user';
import LinkDatabaseUserDialog from '@/pages/database-users/components/link-dialog';
import PhpExtensionsDialog from '@/pages/php/components/extensions-dialog';
import PhpIniDialog from '@/pages/php/components/ini-dialog';
import ServerProviderEditDialog from '@/pages/server-providers/components/edit-dialog';
import DnsProviderEditDialog from '@/pages/dns-providers/components/edit-dialog';
import NotificationChannelEditDialog from '@/pages/notification-channels/components/edit-dialog';
import MailProviderEditDialog from '@/pages/mail/components/edit-dialog';
import ServiceConfigFileDialog from '@/pages/services/components/config-file-dialog';
import ServiceNetworkingDialog from '@/pages/services/components/networking-dialog';
import CreateHostedDomain from '@/pages/hosted-domains/components/create-hosted-domain';
import EditHostedDomain from '@/pages/hosted-domains/components/edit-hosted-domain';
import FirewallRuleForm from '@/pages/firewall/components/form';
import ServerIpForm from '@/pages/server-network/components/form';
import RecordForm from '@/pages/domains/components/record-form';
import ScriptForm from '@/pages/scripts/components/form';
import EditCommand from '@/pages/commands/components/edit-command';
import EditRedirect from '@/pages/redirects/components/edit-redirect';
import CreateBackup from '@/pages/backups/components/create-backup';
import EditBackup from '@/pages/backups/components/edit-backup';
import RestoreBackup from '@/pages/backups/components/restore-backup';
import SiteFeatureAction from '@/pages/site-features/components/feature-action';
import ServerFeatureAction from '@/pages/server-features/components/feature-action';
import Fail2banForm from '@/pages/security/components/fail2ban-form';
import RepositoryForm from '@/pages/security/components/repository-form';
import PhpSettingsDialog from '@/pages/site-settings/components/php-settings-dialog';
import CreateNetwork from '@/pages/networks/components/create-network';
import AddNetworkServer from '@/pages/networks/components/add-server';
import EditNetworkServer from '@/pages/networks/components/edit-network-server';
import NetworkFirewallRuleForm from '@/pages/networks/components/firewall-rule-form';
import AddNetworkPeer from '@/pages/networks/components/add-peer';
import PeerConfigDialog from '@/pages/networks/components/peer-config';
import CreateApplication from '@/pages/applications/components/create-application';
import EnvironmentForm from '@/pages/applications/components/environment-form';
import DeleteApplicationResource from '@/pages/applications/components/delete-dialog';
import AddComponent from '@/pages/applications/components/add-component';
import DeleteComponent from '@/pages/applications/components/delete-component';
import VariableForm from '@/pages/applications/components/variable-form';
import ImportEnv from '@/pages/applications/components/import-env';
import DeploymentScriptEditor from '@/pages/applications/components/deployment-script';
import DomainForm from '@/pages/applications/components/domain-form';
import AttachResource from '@/pages/applications/components/attach-resource';
import EnvironmentSheet from '@/pages/applications/components/environment-sheet';
import WorkflowActionForm from '@/pages/workflows/components/action-form';
import WorkflowRun from '@/pages/workflows/components/run';
import ServerKeyRotateDialog from '@/pages/server-keys/components/rotate-dialog';
import ServerKeyScheduleDialog from '@/pages/server-keys/components/schedule-dialog';
import ServerKeyHeldDialog from '@/pages/server-keys/components/held-dialog';

export type DialogControlProps = { open: boolean; onOpenChange: (open: boolean) => void };

export const dialogs = {
  logViewer: LogViewerDialog,
  confirm: ConfirmationDialog,
  confirmPassword: ConfirmPasswordDialog,
  setupGuide: SetupGuideDialog,
  storageProviderEdit: StorageProviderEditDialog,
  pluginLogs: PluginLogsDialog,
  workerLogs: WorkerLogsDialog,
  workerEnv: WorkerEnvDialog,
  cronjobForm: CronJobForm,
  workerForm: WorkerForm,
  activateServerSsl: ActivateServerSslDialog,
  sourceControlEdit: SourceControlEditDialog,
  dataRetention: DataRetentionDialog,
  databaseCreate: CreateDatabaseDialog,
  databaseUserCreate: CreateDatabaseUserDialog,
  databaseUserEdit: EditDatabaseUserDialog,
  databaseUserLink: LinkDatabaseUserDialog,
  phpExtensions: PhpExtensionsDialog,
  phpIni: PhpIniDialog,
  serverProviderEdit: ServerProviderEditDialog,
  dnsProviderEdit: DnsProviderEditDialog,
  notificationChannelEdit: NotificationChannelEditDialog,
  mailProviderEdit: MailProviderEditDialog,
  serviceConfigFile: ServiceConfigFileDialog,
  serviceNetworking: ServiceNetworkingDialog,
  createHostedDomain: CreateHostedDomain,
  editHostedDomain: EditHostedDomain,
  firewallForm: FirewallRuleForm,
  serverIpForm: ServerIpForm,
  dnsRecordForm: RecordForm,
  scriptForm: ScriptForm,
  commandEdit: EditCommand,
  redirectEdit: EditRedirect,
  backupCreate: CreateBackup,
  backupEdit: EditBackup,
  backupRestore: RestoreBackup,
  siteFeatureAction: SiteFeatureAction,
  serverFeatureAction: ServerFeatureAction,
  fail2banForm: Fail2banForm,
  aptRepositoryForm: RepositoryForm,
  phpSettings: PhpSettingsDialog,
  networkCreate: CreateNetwork,
  networkAddServer: AddNetworkServer,
  networkEditServer: EditNetworkServer,
  networkFirewallForm: NetworkFirewallRuleForm,
  networkAddPeer: AddNetworkPeer,
  networkPeerConfig: PeerConfigDialog,
  createApplication: CreateApplication,
  createEnvironment: EnvironmentForm,
  deleteApplicationResource: DeleteApplicationResource,
  addComponent: AddComponent,
  deleteComponent: DeleteComponent,
  variableForm: VariableForm,
  importEnv: ImportEnv,
  environmentDeploymentScript: DeploymentScriptEditor,
  environmentDomainForm: DomainForm,
  attachResource: AttachResource,
  environmentSheet: EnvironmentSheet,
  workflowActionForm: WorkflowActionForm,
  workflowRun: WorkflowRun,
  serverKeyRotate: ServerKeyRotateDialog,
  serverKeySchedule: ServerKeyScheduleDialog,
  serverKeyHeld: ServerKeyHeldDialog,
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
} as const satisfies Record<string, ComponentType<any>>;

export type DialogRegistry = typeof dialogs;

export const routeDialogs: ReadonlyArray<keyof DialogRegistry> = ['environmentSheet'];

export type ConsumerProps<C> = C extends ComponentType<infer P> ? Omit<P, keyof DialogControlProps> : never;
