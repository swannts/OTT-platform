import { varAlpha } from '../../styles';

// ----------------------------------------------------------------------

export const customScrollbar = (theme) => {
  const thumbColor = varAlpha(theme.vars.palette.grey['500Channel'], 0.36);
  const thumbHoverColor = varAlpha(theme.vars.palette.grey['500Channel'], 0.56);

  return {
    scrollbarWidth: 'thin',
    scrollbarColor: `${thumbColor} transparent`,
    '&::-webkit-scrollbar': {
      width: 6,
      height: 6,
    },
    '&::-webkit-scrollbar-track': {
      background: 'transparent',
    },
    '&::-webkit-scrollbar-thumb': {
      borderRadius: 999,
      backgroundColor: thumbColor,
    },
    '&::-webkit-scrollbar-thumb:hover': {
      backgroundColor: thumbHoverColor,
    },
    '&::-webkit-scrollbar-corner': {
      background: 'transparent',
    },
  };
};

const MuiCssBaseline = {
  /** **************************************
   * STYLE
   *************************************** */
  styleOverrides: (theme) => ({
    '*': customScrollbar(theme),
  }),
};

// ----------------------------------------------------------------------

export const cssBaseline = { MuiCssBaseline };
