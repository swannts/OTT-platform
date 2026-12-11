import { buttonClasses } from '@mui/material/Button';
import { loadingButtonClasses } from '@mui/lab/LoadingButton';

import { varAlpha, stylesMode } from '../../styles';

const COLORS = ['primary', 'secondary', 'info', 'success', 'warning', 'error'];

function styleColors(ownerState, styles) {
  const outputStyle = COLORS.reduce((acc, color) => {
    if (!ownerState.disabled && ownerState.color === color) {
      acc = styles(color);
    }
    return acc;
  }, {});

  return outputStyle;
}

// ----------------------------------------------------------------------

const MuiButtonBase = {
  /** **************************************
   * STYLE
   *************************************** */
  styleOverrides: { root: ({ theme }) => ({ fontFamily: theme.typography.fontFamily }) },
};

// ----------------------------------------------------------------------

const softVariant = {
  colors: COLORS.map((color) => ({
    props: ({ ownerState }) =>
      !ownerState.disabled && ownerState.variant === 'soft' && ownerState.color === color,
    style: ({ theme }) => ({
      color: theme.vars.palette[color].dark,
      backgroundColor: varAlpha(theme.vars.palette[color].mainChannel, 0.08),
      '&:hover': {
        backgroundColor: varAlpha(theme.vars.palette[color].mainChannel, 0.16),
      },
      [stylesMode.dark]: {
        color: theme.vars.palette[color].light,
        backgroundColor: varAlpha(theme.vars.palette[color].mainChannel, 0.14),
        '&:hover': {
          backgroundColor: varAlpha(theme.vars.palette[color].mainChannel, 0.24),
        },
      },
    }),
  })),
  base: [
    {
      props: ({ ownerState }) => ownerState.variant === 'soft',
      style: ({ theme }) => ({
        backgroundColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.08),
        '&:hover': {
          backgroundColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.16),
        },
        [`&.${buttonClasses.disabled}`]: {
          backgroundColor: theme.vars.palette.action.disabledBackground,
        },
        [`& .${loadingButtonClasses.loadingIndicatorStart}`]: { left: 14 },
        [`& .${loadingButtonClasses.loadingIndicatorEnd}`]: { right: 14 },
        [`&.${buttonClasses.sizeSmall}`]: {
          [`& .${loadingButtonClasses.loadingIndicatorStart}`]: { left: 10 },
          [`& .${loadingButtonClasses.loadingIndicatorEnd}`]: { right: 10 },
        },
      }),
    },
  ],
};

const MuiButton = {
  /** **************************************
   * DEFAULT PROPS
   *************************************** */
  defaultProps: { color: 'inherit', disableElevation: true },

  /** **************************************
   * VARIANTS
   *************************************** */
  variants: [
    /**
     * @variant soft
     */
    ...[...softVariant.base, ...softVariant.colors],
  ],

  /** **************************************
   * STYLE
   *************************************** */
  styleOverrides: {
    root: ({ theme }) => ({
      fontWeight: 600,
      whiteSpace: 'nowrap',
      borderRadius: theme.shape.borderRadius,
      transition: theme.transitions.create(
        ['background-color', 'border-color', 'box-shadow', 'color'],
        { duration: theme.transitions.duration.short }
      ),
    }),
    /**
     * @variant contained
     */
    contained: ({ theme, ownerState }) => {
      const styled = {
        colors: styleColors(ownerState, (color) => ({
          '&:hover': { boxShadow: theme.customShadows[color] },
        })),
        inheritColor: {
          ...(ownerState.color === 'inherit' &&
            !ownerState.disabled && {
              color: theme.vars.palette.common.white,
              backgroundColor: theme.vars.palette.grey[800],
              '&:hover': {
                boxShadow: theme.customShadows.z8,
                backgroundColor: theme.vars.palette.grey[700],
              },
              [stylesMode.dark]: {
                color: theme.vars.palette.grey[800],
                backgroundColor: theme.vars.palette.common.white,
                '&:hover': { backgroundColor: theme.vars.palette.grey[400] },
              },
            }),
        },
      };
      return { ...styled.inheritColor, ...styled.colors };
    },
    /**
     * @variant outlined
     */
    outlined: ({ theme, ownerState }) => {
      const styled = {
        colors: styleColors(ownerState, (color) => ({
          borderColor: varAlpha(theme.vars.palette[color].mainChannel, 0.36),
          backgroundColor: theme.vars.palette.background.paper,
          '&:hover': {
            borderColor: theme.vars.palette[color].main,
            backgroundColor: varAlpha(theme.vars.palette[color].mainChannel, 0.08),
          },
        })),
        inheritColor: {
          ...(ownerState.color === 'inherit' &&
            !ownerState.disabled && {
              color: theme.vars.palette.text.primary,
              borderColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.24),
              backgroundColor: theme.vars.palette.background.paper,
              boxShadow: `0 1px 2px 0 ${varAlpha(theme.vars.palette.grey['500Channel'], 0.1)}`,
              '&:hover': {
                borderColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.44),
                backgroundColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.06),
              },
              [stylesMode.dark]: {
                backgroundColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.08),
                borderColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.24),
                boxShadow: 'none',
                '&:hover': {
                  borderColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.44),
                  backgroundColor: varAlpha(theme.vars.palette.grey['500Channel'], 0.14),
                },
              },
            }),
        },
        base: {},
      };
      return { ...styled.base, ...styled.inheritColor, ...styled.colors };
    },
    /**
     * @variant text
     */
    text: ({ ownerState, theme }) => {
      const styled = {
        colors: styleColors(ownerState, (color) => ({
          '&:hover': {
            backgroundColor: varAlpha(theme.vars.palette[color].mainChannel, 0.08),
          },
        })),
        inheritColor: {
          ...(ownerState.color === 'inherit' &&
            !ownerState.disabled && {
              '&:hover': { backgroundColor: theme.vars.palette.action.hover },
            }),
        },
      };
      return { ...styled.inheritColor, ...styled.colors };
    },
    /**
     * @size
     */
    sizeSmall: ({ ownerState }) => ({
      height: 32,
      ...(ownerState.variant === 'text'
        ? { paddingLeft: '10px', paddingRight: '10px' }
        : { paddingLeft: '12px', paddingRight: '12px' }),
    }),
    sizeMedium: ({ ownerState }) => ({
      height: 38,
      ...(ownerState.variant === 'text'
        ? { paddingLeft: '12px', paddingRight: '12px' }
        : { paddingLeft: '16px', paddingRight: '16px' }),
    }),
    sizeLarge: ({ ownerState }) => ({
      height: 46,
      ...(ownerState.variant === 'text'
        ? { paddingLeft: '14px', paddingRight: '14px' }
        : { paddingLeft: '20px', paddingRight: '20px' }),
    }),
  },
};

// ----------------------------------------------------------------------

export const button = { MuiButtonBase, MuiButton };
