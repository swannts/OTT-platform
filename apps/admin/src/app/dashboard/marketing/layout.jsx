import { MarketingOperationsPage } from 'src/features/marketing/MarketingOperationsPage';

export default function Layout({ children }) {
  return (
    <>
      <MarketingOperationsPage />
      {children}
    </>
  );
}
