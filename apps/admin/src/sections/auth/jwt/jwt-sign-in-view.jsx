'use client';

import { z as zod } from 'zod';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';

import TextField from '@mui/material/TextField';
import Button from '@mui/material/Button';
import Alert from '@mui/material/Alert';
import Stack from '@mui/material/Stack';
import IconButton from '@mui/material/IconButton';
import Typography from '@mui/material/Typography';
import LoadingButton from '@mui/lab/LoadingButton';
import InputAdornment from '@mui/material/InputAdornment';

import { paths } from 'src/routes/paths';
import { useRouter } from 'src/routes/hooks';

import { useBoolean } from 'src/hooks/use-boolean';

import { Iconify } from 'src/components/iconify';
import { Form, Field } from 'src/components/hook-form';

import axios from 'src/utils/axios';
import { useAuthContext } from 'src/auth/hooks';
import { signInWithPassword } from 'src/auth/context/jwt';
import { isAdminShowcaseMode } from 'src/lib/showcase-admin-data';

// ----------------------------------------------------------------------

export const SignInSchema = zod.object({
  email: zod
    .string()
    .min(1, { message: 'Email is required!' })
    .email({ message: 'Email must be a valid email address!' }),
  password: zod
    .string()
    .min(1, { message: 'Password is required!' })
    .min(6, { message: 'Password must be at least 6 characters!' }),
});

// ----------------------------------------------------------------------

export function JwtSignInView() {
  const router = useRouter();

  const { checkUserSession } = useAuthContext();

  const [errorMsg, setErrorMsg] = useState('');
  const [mfaStage, setMfaStage] = useState(null); // null | 'verify' | 'enroll'
  const [mfaCode, setMfaCode] = useState('');
  const [mfaEnrollment, setMfaEnrollment] = useState(null);
  const [mfaSubmitting, setMfaSubmitting] = useState(false);

  const password = useBoolean();
  const isShowcase = isAdminShowcaseMode();

  const defaultValues = isShowcase
    ? { email: 'admin@tihd.tv', password: 'ShowcaseAdmin123!' }
    : { email: '', password: '' };

  const methods = useForm({
    resolver: zodResolver(SignInSchema),
    defaultValues,
  });

  const {
    handleSubmit,
    formState: { isSubmitting },
  } = methods;

  const onSubmit = handleSubmit(async (data) => {
    setErrorMsg('');

    try {
      await signInWithPassword({ email: data.email, password: data.password });
      await checkUserSession?.();

      router.push(paths.dashboard.root);
    } catch (error) {
      const status = error?.response?.status;
      const responseData = error?.response?.data;
      if (status === 403 && responseData?.mfa_required) {
        if (responseData?.mfa_enrolled === false) {
          const enrollRes = await axios.post('/api/admin/security/mfa/enroll');
          setMfaEnrollment(enrollRes.data?.data || null);
          setMfaStage('enroll');
        } else {
          setMfaStage('verify');
        }
        return;
      }
      const responseMessage = responseData?.message;
      const message =
        status === 401 || status === 422
          ? 'Email or password is incorrect, or this account does not have administrator access.'
          : status === 429
            ? responseMessage || 'Too many sign-in attempts. Please wait and try again.'
            : !error?.response
              ? 'Unable to reach the sign-in service. Check your connection and try again.'
              : 'We could not sign you in. Please try again.';

      setErrorMsg(message);
    }
  });

  const renderHead = (
    <Stack spacing={1.5} sx={{ mb: 5 }}>
      <Typography variant="h5">Sign in to your account</Typography>

      <Typography variant="body2" sx={{ color: 'text.secondary' }}>
        Sign in with an authorized OTT administrator account.
      </Typography>

      {isShowcase && (
        <Alert severity="info" sx={{ mt: 1 }}>
          Demo showcase credentials prefilled — click Sign in to continue.
        </Alert>
      )}
    </Stack>
  );

  const renderForm = (
    <Stack spacing={3}>
      <Field.Text name="email" label="Email address" InputLabelProps={{ shrink: true }} />

      <Stack spacing={1.5}>
        <Typography variant="body2" color="text.secondary" sx={{ alignSelf: 'flex-end' }}>
          Contact your platform administrator for account help.
        </Typography>

        <Field.Text
          name="password"
          label="Password"
          placeholder="6+ characters"
          type={password.value ? 'text' : 'password'}
          InputLabelProps={{ shrink: true }}
          InputProps={{
            endAdornment: (
              <InputAdornment position="end">
                <IconButton onClick={password.onToggle} edge="end">
                  <Iconify icon={password.value ? 'solar:eye-bold' : 'solar:eye-closed-bold'} />
                </IconButton>
              </InputAdornment>
            ),
          }}
        />
      </Stack>

      <LoadingButton
        fullWidth
        color="inherit"
        size="large"
        type="submit"
        variant="contained"
        loading={isSubmitting}
        loadingIndicator="Sign in..."
      >
        Sign in
      </LoadingButton>
    </Stack>
  );

  const handleMfaSubmit = async () => {
    setErrorMsg('');
    setMfaSubmitting(true);
    try {
      if (mfaStage === 'enroll') {
        await axios.post('/api/admin/security/mfa/confirm', { code: mfaCode });
      } else {
        await axios.post('/api/admin/security/mfa/verify', { code: mfaCode });
      }
      await checkUserSession?.();
      router.push(paths.dashboard.root);
    } catch (err) {
      setErrorMsg(err?.response?.data?.message || 'Invalid MFA verification code.');
    } finally {
      setMfaSubmitting(false);
    }
  };

  return (
    <>
      {renderHead}

      {errorMsg && <Alert severity="error" sx={{ mb: 3 }}>{errorMsg}</Alert>}

      {mfaStage ? (
        <Stack spacing={2.5}>
          {mfaStage === 'enroll' && mfaEnrollment && (
            <Alert severity="info">
              <Typography variant="subtitle2">Set up Authenticator MFA</Typography>
              <Typography variant="caption" display="block">Secret: {mfaEnrollment.secret}</Typography>
              <Typography variant="caption" display="block">
                Recovery codes: {(mfaEnrollment.recovery_codes || []).join(', ')}
              </Typography>
            </Alert>
          )}
          <TextField
            fullWidth
            label={mfaStage === 'enroll' ? 'Enter 6-digit TOTP code' : 'TOTP or Recovery Code'}
            value={mfaCode}
            onChange={(e) => setMfaCode(e.target.value)}
          />
          <Button
            fullWidth
            size="large"
            variant="contained"
            disabled={mfaSubmitting || mfaCode.trim().length < 6}
            onClick={handleMfaSubmit}
          >
            {mfaSubmitting ? 'Verifying...' : 'Verify MFA & Continue'}
          </Button>
        </Stack>
      ) : (
        <Form methods={methods} onSubmit={onSubmit}>
          {renderForm}
        </Form>
      )}
    </>
  );
}
