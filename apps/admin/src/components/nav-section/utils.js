import { isExternalLink, removeLastSlash } from 'src/routes/utils';

// ----------------------------------------------------------------------

export function normalizeNavPath(path) {
  if (!path || typeof path !== 'string') {
    return '';
  }

  if (path.startsWith('#') || isExternalLink(path)) {
    return '';
  }

  const [withoutHash] = path.split('#');
  const [pathnameOnly] = withoutHash.split('?');

  return removeLastSlash(pathnameOnly || '/');
}

// ----------------------------------------------------------------------

function collectMatchingPaths(items, currentPath, matches) {
  if (!Array.isArray(items)) {
    return;
  }

  items.forEach((item) => {
    const candidatePath = normalizeNavPath(item?.path);

    if (candidatePath) {
      const isExact = currentPath === candidatePath;
      const isNestedPrefix =
        candidatePath !== '/' &&
        candidatePath !== '/dashboard' &&
        currentPath.startsWith(`${candidatePath}/`);

      if (isExact || isNestedPrefix) {
        matches.push(candidatePath);
      }
    }

    if (Array.isArray(item?.children) && item.children.length > 0) {
      collectMatchingPaths(item.children, currentPath, matches);
    }
  });
}

// ----------------------------------------------------------------------

export function resolveActiveNavPath(groups, pathname) {
  const currentPath = normalizeNavPath(pathname);

  if (!currentPath || !Array.isArray(groups)) {
    return '';
  }

  const matches = [];

  groups.forEach((group) => {
    collectMatchingPaths(group?.items, currentPath, matches);
  });

  if (matches.length === 0) {
    return '';
  }

  return matches.reduce((longest, candidate) =>
    candidate.length > longest.length ? candidate : longest
  );
}

// ----------------------------------------------------------------------

export function isNavItemActive(item, activeNavPath) {
  if (!activeNavPath || !item) {
    return false;
  }

  if (normalizeNavPath(item.path) === activeNavPath) {
    return true;
  }

  return Array.isArray(item.children)
    ? item.children.some((child) => isNavItemActive(child, activeNavPath))
    : false;
}

// ----------------------------------------------------------------------

export function isNavGroupActive(items, activeNavPath) {
  if (!activeNavPath || !Array.isArray(items)) {
    return false;
  }

  return items.some((item) => isNavItemActive(item, activeNavPath));
}
