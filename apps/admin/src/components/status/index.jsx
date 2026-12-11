import Chip from '@mui/material/Chip';
import Button from '@mui/material/Button';

// ----------------------------------------------------------------------

const SUCCESS_STATUSES = new Set([
  'active',
  'approved',
  'published',
  'completed',
  'complete',
  'paid',
  'settled',
  'verified',
  'matched',
  'succeeded',
  'success',
  'enabled',
  'online',
  'healthy',
  'ok',
  'up',
  'resolved',
  'ready',
  'certified',
  'accepted',
  'fulfilled',
  'valid',
  'granted',
  'live',
  'passed',
  'current',
  'done',
  'running',
  'posted',
  'connected',
  'compliant',
  'yes',
  'true',
]);

const WARNING_STATUSES = new Set([
  'pending',
  'pending_approval',
  'pending_review',
  'pending_execution',
  'awaiting_approval',
  'awaiting_review',
  'in_review',
  'under_review',
  'in_progress',
  'processing',
  'queued',
  'waiting',
  'paused',
  'degraded',
  'warning',
  'warn',
  'needs_changes',
  'changes_requested',
  'escalated',
  'expiring',
  'expiring_soon',
  'partial',
  'partially_paid',
  'partially_settled',
  'medium',
  'moderate',
  'trial',
  'trialing',
  'scheduled_change',
  'unmatched',
  'disputed',
  'open',
  'assigned',
  'on_hold',
  'hold',
  'review',
  'submitted',
  'retrying',
  'retry',
  'approved_unpaid',
  'unfulfilled',
  'pending_verification',
  'pending_payment',
  'grace_period',
]);

const ERROR_STATUSES = new Set([
  'rejected',
  'failed',
  'failure',
  'error',
  'denied',
  'revoked',
  'suspended',
  'blocked',
  'banned',
  'cancelled',
  'canceled',
  'expired',
  'terminated',
  'deleted',
  'critical',
  'high',
  'urgent',
  'overdue',
  'down',
  'unhealthy',
  'offline',
  'quarantined',
  'void',
  'voided',
  'refunded',
  'chargeback',
  'revoke_required',
  'breached',
  'sla_breached',
  'takedown',
  'taken_down',
  'unverified',
  'invalid',
  'flagged',
  'malicious',
  'no',
]);

const INFO_STATUSES = new Set([
  'scheduled',
  'upcoming',
  'planned',
  'new',
  'created',
  'invited',
  'sent',
  'delivered',
  'info',
  'complimentary',
  'comp',
  'low',
  'waived',
  'acknowledged',
  'reassigned',
  'exported',
  'generating',
  'uploading',
  'transcoding',
  'encoding',
  'probing',
  'loading',
  'requested',
  'preview',
]);

const DEFAULT_STATUSES = new Set([
  'draft',
  'inactive',
  'disabled',
  'archived',
  'closed',
  'unassigned',
  'none',
  'unknown',
  'n/a',
  'unavailable',
  'superseded',
  'ended',
  'off',
  'false',
  'not_configured',
]);

export function normalizeStatusKey(status) {
  if (status === null || status === undefined) {
    return '';
  }
  return String(status)
    .trim()
    .toLowerCase()
    .replace(/[\s-]+/g, '_');
}

export function getStatusColor(status) {
  const key = normalizeStatusKey(status);
  if (!key) return 'default';
  if (SUCCESS_STATUSES.has(key)) return 'success';
  if (WARNING_STATUSES.has(key)) return 'warning';
  if (ERROR_STATUSES.has(key)) return 'error';
  if (INFO_STATUSES.has(key)) return 'info';
  if (DEFAULT_STATUSES.has(key)) return 'default';

  // Prefix / substring fallbacks for composite statuses
  if (key.includes('approv') && !key.includes('pending') && !key.includes('await')) return 'success';
  if (key.includes('pending') || key.includes('review') || key.includes('wait') || key.includes('pause') || key.includes('warn')) return 'warning';
  if (key.includes('reject') || key.includes('fail') || key.includes('error') || key.includes('revok') || key.includes('cancel') || key.includes('expir') || key.includes('suspend') || key.includes('breach') || key.includes('block')) return 'error';
  if (key.includes('schedul') || key.includes('process') || key.includes('sync')) return 'info';

  return 'default';
}

export function formatStatusLabel(status) {
  if (status === null || status === undefined || status === '') return '—';
  const text = String(status).replace(/[_-]+/g, ' ').trim();
  return text.charAt(0).toUpperCase() + text.slice(1);
}

// ----------------------------------------------------------------------

const ACTION_COLOR_MAP = {
  // Informational / analytics
  analytics: 'info',
  insights: 'info',
  metrics: 'info',
  preview: 'info',
  history: 'info',
  audit: 'info',
  export: 'info',
  download: 'info',
  // View / inspect
  details: 'inherit',
  view: 'inherit',
  open: 'inherit',
  inspect: 'inherit',
  manage: 'primary',
  // Edit / update
  edit: 'primary',
  update: 'primary',
  configure: 'primary',
  // Positive / approval transitions
  approve: 'success',
  publish: 'success',
  activate: 'success',
  enable: 'success',
  restore: 'success',
  resolve: 'success',
  complete: 'success',
  verify: 'success',
  certify: 'success',
  pay: 'success',
  settle: 'success',
  post: 'success',
  // Workflow / attention transitions
  submit: 'warning',
  review: 'warning',
  pause: 'warning',
  suspend: 'warning',
  escalate: 'warning',
  retry: 'warning',
  requeue: 'warning',
  waive: 'warning',
  reassign: 'warning',
  hold: 'warning',
  // Destructive / negative transitions
  delete: 'error',
  remove: 'error',
  reject: 'error',
  revoke: 'error',
  cancel: 'error',
  disable: 'error',
  archive: 'error',
  takedown: 'error',
  quarantine: 'error',
  void: 'error',
  refund: 'error',
  close: 'error',
};

export function getActionButtonColor(action) {
  const key = normalizeStatusKey(action);
  if (!key) return 'inherit';
  if (ACTION_COLOR_MAP[key]) return ACTION_COLOR_MAP[key];

  if (key.includes('analytic') || key.includes('metric') || key.includes('preview') || key.includes('export') || key.includes('download')) return 'info';
  if (key.includes('approv') || key.includes('publish') || key.includes('activat') || key.includes('enabl') || key.includes('restor') || key.includes('resolv') || key.includes('complet') || key.includes('pay') || key.includes('settl')) return 'success';
  if (key.includes('delet') || key.includes('reject') || key.includes('revok') || key.includes('cancel') || key.includes('remov') || key.includes('disabl') || key.includes('archiv') || key.includes('void') || key.includes('refund') || key.includes('takedown')) return 'error';
  if (key.includes('submit') || key.includes('review') || key.includes('paus') || key.includes('suspend') || key.includes('retry') || key.includes('escalat') || key.includes('waiv')) return 'warning';
  if (key.includes('edit') || key.includes('updat') || key.includes('manag')) return 'primary';

  return 'inherit';
}

export function StatusChip({ status, label, variant = 'soft', size = 'small', sx, ...other }) {
  return (
    <Chip
      size={size}
      variant={variant}
      color={getStatusColor(status)}
      label={label ?? formatStatusLabel(status)}
      sx={{ fontWeight: 600, ...sx }}
      {...other}
    />
  );
}

export function ActionButton({ action, color, variant = 'soft', size = 'small', sx, children, ...other }) {
  const resolvedColor = color ?? getActionButtonColor(action || (typeof children === 'string' ? children : ''));
  return (
    <Button
      size={size}
      variant={variant}
      color={resolvedColor}
      sx={{ minWidth: 'auto', px: 1.25, ...sx }}
      {...other}
    >
      {children}
    </Button>
  );
}
