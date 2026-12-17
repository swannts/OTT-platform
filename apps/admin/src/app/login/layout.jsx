import { Suspense } from 'react';
import { GuestGuard } from 'src/auth/guard';
import { AuthSplitLayout } from 'src/layouts/auth-split';
import { SplashScreen } from 'src/components/loading-screen';

export default function Layout({ children }) {
  return (
    <Suspense fallback={<SplashScreen />}>
      <GuestGuard>
        <AuthSplitLayout section={{ title: 'Hi, Welcome back' }}>{children}</AuthSplitLayout>
      </GuestGuard>
    </Suspense>
  );
}
