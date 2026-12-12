import { CONFIG } from 'src/config-global';
import { IntegrationSettingsPage } from 'src/features/settings/IntegrationSettingsPage';

export const metadata = { title: `Integrations | Dashboard - ${CONFIG.site.name}` };

export default function Page() {
  return <IntegrationSettingsPage />;
}
