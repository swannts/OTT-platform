'use client';

import { useMemo, useCallback } from 'react';

import { useRouter, usePathname, useSearchParams } from 'src/routes/hooks';

// ----------------------------------------------------------------------

export function useUrlTabs(allowedTabs, defaultTab, options = {}) {
  const { param = 'tab', legacyParams = [] } = options;
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const fallback = useMemo(() => {
    if (defaultTab && (!allowedTabs.length || allowedTabs.includes(defaultTab))) {
      return defaultTab;
    }
    return allowedTabs[0] ?? defaultTab ?? '';
  }, [allowedTabs, defaultTab]);

  const requested = useMemo(() => {
    const primary = searchParams.get(param);
    if (primary) return primary;
    for (let i = 0; i < legacyParams.length; i += 1) {
      const legacy = searchParams.get(legacyParams[i]);
      if (legacy) return legacy;
    }
    return null;
  }, [legacyParams, param, searchParams]);

  const value = requested && allowedTabs.includes(requested) ? requested : fallback;

  const setValue = useCallback(
    (nextTab, { replace = false } = {}) => {
      const resolved = allowedTabs.includes(nextTab) ? nextTab : fallback;
      const params = new URLSearchParams(searchParams.toString());

      for (let i = 0; i < legacyParams.length; i += 1) {
        params.delete(legacyParams[i]);
      }

      if (!resolved || resolved === fallback) {
        params.delete(param);
      } else {
        params.set(param, resolved);
      }

      const query = params.toString();
      const target = query ? `${pathname}?${query}` : pathname;
      if (replace) {
        router.replace(target, { scroll: false });
      } else {
        router.push(target, { scroll: false });
      }
    },
    [allowedTabs, fallback, legacyParams, param, pathname, router, searchParams],
  );

  const onChange = useCallback(
    (_, nextTab) => {
      setValue(nextTab);
    },
    [setValue],
  );

  return useMemo(() => ({ value, setValue, onChange }), [onChange, setValue, value]);
}
