import Box from '@mui/material/Box';
import Container from '@mui/material/Container';
import Divider from '@mui/material/Divider';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';

import { CONFIG } from 'src/config-global';
import { Logo } from 'src/components/logo';

const SITE_NAME = (CONFIG.site.name || '').trim();
const COPYRIGHT = `© ${new Date().getFullYear()}${SITE_NAME ? ` ${SITE_NAME}.` : ''} All rights reserved.`;

export function Footer({ sx }) {
  return (
    <Box component="footer" sx={{ bgcolor: 'background.default', ...sx }}>
      <Divider />
      <Container>
        <Stack
          direction={{ xs: 'column', sm: 'row' }}
          spacing={2}
          alignItems="center"
          justifyContent="space-between"
          sx={{ py: 4 }}
        >
          <Logo />
          <Typography variant="caption" color="text.secondary" align="center">
            {COPYRIGHT}
          </Typography>
        </Stack>
      </Container>
    </Box>
  );
}

export function HomeFooter({ sx }) {
  return (
    <Box component="footer" sx={{ py: 4, textAlign: 'center', bgcolor: 'background.default', ...sx }}>
      <Container>
        <Logo />
        <Typography sx={{ mt: 1 }} variant="caption" color="text.secondary">
          {COPYRIGHT}
        </Typography>
      </Container>
    </Box>
  );
}
