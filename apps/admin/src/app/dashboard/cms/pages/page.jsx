import { CONFIG } from 'src/config-global';
import { CmsPagesPage } from 'src/features/cms/CmsPagesPage';

export const metadata = { title: `Static pages | Dashboard - ${CONFIG.site.name}` };

export default function Page() {
  return <CmsPagesPage />;
}
