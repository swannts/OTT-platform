import { usePathname } from './use-pathname';
import { hasParams, removeParams, isExternalLink, removeLastSlash } from '../utils';

// ----------------------------------------------------------------------

export function useActiveLink(itemPath, deep = true) {
  const pathname = removeLastSlash(usePathname());

  const pathHasParams = hasParams(itemPath);

  /* Start check */
  const notValid = !itemPath || itemPath.startsWith('#') || isExternalLink(itemPath);

  if (notValid) {
    return false;
  }
  /* End check */

  const normalizedItemPath = removeLastSlash(
    typeof window !== 'undefined'
      ? removeParams(itemPath)
      : itemPath.split('#')[0].split('?')[0] || '/'
  );

  /**
   * [1] Apply for Item has children or has params.
   */
  const isDeep = deep || pathHasParams;

  if (isDeep) {
    const isExactMatch = pathname === normalizedItemPath;
    const isNestedMatch =
      normalizedItemPath !== '/' &&
      normalizedItemPath !== '/dashboard' &&
      pathname.startsWith(`${normalizedItemPath}/`);

    return isExactMatch || isNestedMatch;
  }

  /**
   * [1] Normal: active
   * @itemPath 			 = '/dashboard/calendar'
   * @match pathname = '/dashboard/calendar'
   */
  return pathname === normalizedItemPath;
}
