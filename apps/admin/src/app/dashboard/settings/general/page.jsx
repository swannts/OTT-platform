import { CONFIG } from 'src/config-global';
import { GeneralSettingsPage } from 'src/features/settings/GeneralSettingsPage';

export const metadata = { title: `General settings | Dashboard - ${CONFIG.site.name}` };

export default function Page() {
  return <GeneralSettingsPage />;
}
