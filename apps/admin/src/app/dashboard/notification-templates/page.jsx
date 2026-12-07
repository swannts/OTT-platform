import { CONFIG } from 'src/config-global';
import { NotificationTemplatesPage } from 'src/features/notifications/NotificationTemplatesPage';

export const metadata = { title: `Notification templates | Dashboard - ${CONFIG.site.name}` };

export default function Page() {
  return <NotificationTemplatesPage />;
}
