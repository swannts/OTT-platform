'use client';

import { useMemo, useCallback } from 'react';

import { useRouter, usePathname } from 'src/routes/hooks';

// ----------------------------------------------------------------------

function normalizePath(path) {
  if (!path || path === '/') return '/';
  return path.replace(/\/+$/, '');
}

export function useUrlTabs(basePath, allowedTabs, defaultTab) {
  const router = useRouter();
  const pathname = normalizePath(usePathname());
  const normalizedBase = normalizePath(basePath);

  const fallback = useMemo(() => {
    if (defaultTab && (!allowedTabs.length || allowedTabs.includes(defaultTab))) {
      return defaultTab;
    }
    return allowedTabs[0] ?? defaultTab ?? '';
  }, [allowedTabs, defaultTab]);

  const value = useMemo(() => {
    if (pathname.startsWith(`${normalizedBase}/`)) {
      const segment = pathname.slice(normalizedBase.length + 1).split('/')[0];
      if (segment && allowedTabs.includes(segment)) {
        return segment;
      }
    }
    return fallback;
  }, [allowedTabs, fallback, normalizedBase, pathname]);

  const setValue = useCallback(
    (nextTab, { replace = false } = {}) => {
      const resolved = allowedTabs.includes(nextTab) ? nextTab : fallback;
      const target =
        !resolved || resolved === fallback
          ? `${normalizedBase}/`
          : `${normalizedBase}/${resolved}/`;

      if (normalizePath(target) === pathname) return;

      if (replace) {
        router.replace(target, { scroll: false });
      } else {
        router.push(target, { scroll: false });
      }
    },
    [allowedTabs, fallback, normalizedBase, pathname, router],
  );

  const onChange = useCallback(
    (_, nextTab) => {
      setValue(nextTab);
    },
    [setValue],
  );

  return useMemo(() => ({ value, setValue, onChange }), [onChange, setValue, value]);
}
