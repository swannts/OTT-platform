'use client';

import IconButton from '@mui/material/IconButton';
import Menu from '@mui/material/Menu';
import MenuItem from '@mui/material/MenuItem';
import Divider from '@mui/material/Divider';
import { cloneElement, isValidElement, useState } from 'react';
import { Iconify } from 'src/components/iconify';

/** Consistent three-dot popup for actions that belong to a table row. */
function extractActionElements(node, actions) {
  if (Array.isArray(node)) return node.map((child) => extractActionElements(child, actions));
  if (!isValidElement(node)) return node;

  // Some older tables use labeled icon buttons instead of ActionButton. Treat
  // those as row actions too, while keeping ordinary icons inside labels intact.
  if (node.props.action || (node.props['aria-label'] && node.props.onClick)) {
    const actionKey = node.props.action || node.props['aria-label'];
    actions.push({
      key: node.key || actionKey,
      label: node.props.action ? node.props.children : node.props['aria-label'],
      onClick: node.props.onClick,
      disabled: node.props.disabled,
      component: node.props.component,
      href: node.props.href,
      target: node.props.target,
      rel: node.props.rel,
      danger: node.props.color === 'error' || ['delete', 'remove', 'reject', 'revoke'].includes(node.props.action),
    });
    return null;
  }

  if (node.props.children !== undefined) {
    const children = extractActionElements(node.props.children, actions);
    if (children === null || (Array.isArray(children) && children.every((child) => child === null || child === false))) {
      return null;
    }
    return cloneElement(node, undefined, children);
  }

  return node;
}

export function RowActionsMenu({ actions = [], children, label = 'Row actions', disabled = false }) {
  const [anchorEl, setAnchorEl] = useState(null);
  const childActions = [];
  const remainingChildren = extractActionElements(children, childActions);
  const availableActions = [...childActions, ...actions.filter(Boolean)];

  if (!availableActions.length) return remainingChildren || null;

  return (
    <>
      {remainingChildren}
      <IconButton
        size="small"
        aria-label={label}
        aria-haspopup="menu"
        disabled={disabled}
        onClick={(event) => {
          event.stopPropagation();
          setAnchorEl(event.currentTarget);
        }}
      >
        <Iconify icon="eva:more-vertical-fill" />
      </IconButton>
      <Menu anchorEl={anchorEl} open={Boolean(anchorEl)} onClose={() => setAnchorEl(null)}>
        {availableActions.map((action, index) => action.divider
          ? <Divider key={`divider-${index}`} />
          : (
            <MenuItem
              key={action.key || action.label}
              component={action.component}
              href={action.href}
              target={action.target}
              rel={action.rel}
              disabled={action.disabled}
              onClick={(event) => {
                event.stopPropagation();
                setAnchorEl(null);
                action.onClick?.(event);
              }}
              sx={action.danger ? { color: 'error.main' } : undefined}
            >
              {action.label}
            </MenuItem>
          ))}
      </Menu>
    </>
  );
}
