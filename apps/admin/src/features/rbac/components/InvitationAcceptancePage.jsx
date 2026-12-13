'use client';

import { z as zod } from 'zod';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useRouter } from 'src/routes/hooks';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { useAppDispatch } from 'src/store/hooks';
import { acceptInvitation } from 'src/store/slices/rbacSlice';

const InvitationSchema = zod
  .object({
    first_name: zod.string().trim().min(1, 'First name is required.'),
    last_name: zod.string().optional().default(''),
    password: zod.string().min(14, 'Password must be at least 14 characters.'),
    password_confirmation: zod.string().min(14, 'Confirm password must be at least 14 characters.'),
  })
  .refine((data) => data.password === data.password_confirmation, {
    message: 'Passwords do not match.',
    path: ['password_confirmation'],
  });

export function InvitationAcceptancePage({ token }) {
  const dispatch = useAppDispatch();
  const router = useRouter();
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const [accepted, setAccepted] = useState(false);

  const methods = useForm({
    resolver: zodResolver(InvitationSchema),
    defaultValues: {
      first_name: '',
      last_name: '',
      password: '',
      password_confirmation: '',
    },
  });

  const submit = methods.handleSubmit(async (formData) => {
    setError('');
    setSaving(true);
    try {
      await dispatch(acceptInvitation({ token, ...formData })).unwrap();
      setAccepted(true);
    } catch (submitError) {
      setError(typeof submitError === 'string' ? submitError : submitError?.message || 'This invitation could not be accepted.');
    } finally {
      setSaving(false);
    }
  });

  return (
    <Box sx={{ minHeight: '100vh', display: 'grid', placeItems: 'center', p: 2 }}>
      <Card sx={{ width: '100%', maxWidth: 520 }}>
        <CardContent sx={{ p: { xs: 3, md: 5 } }}>
          <Form methods={methods} onSubmit={submit}>
            <Stack spacing={2.5}>
              <Box>
                <Typography variant="h4">Accept staff invitation</Typography>
                <Typography color="text.secondary" sx={{ mt: 1 }}>
                  Create your secure administrative account to continue.
                </Typography>
              </Box>
              {error && <Alert severity="error">{error}</Alert>}
              {accepted ? (
                <>
                  <Alert severity="success">
                    Your invitation has been accepted. You can sign in now.
                  </Alert>
                  <Button variant="contained" onClick={() => router.push('/login')}>
                    Go to sign in
                  </Button>
                </>
              ) : (
                <>
                  <Field.Text
                    name="first_name"
                    required
                    label="First name"
                    autoComplete="given-name"
                  />
                  <Field.Text
                    name="last_name"
                    label="Last name"
                    autoComplete="family-name"
                  />
                  <Field.Text
                    name="password"
                    required
                    type="password"
                    label="Password (at least 14 characters)"
                    autoComplete="new-password"
                    inputProps={{ minLength: 14 }}
                  />
                  <Field.Text
                    name="password_confirmation"
                    required
                    type="password"
                    label="Confirm password"
                    autoComplete="new-password"
                    inputProps={{ minLength: 14 }}
                  />
                  <Button type="submit" variant="contained" size="large" disabled={saving || !token}>
                    {saving ? 'Accepting…' : 'Accept invitation'}
                  </Button>
                </>
              )}
            </Stack>
          </Form>
        </CardContent>
      </Card>
    </Box>
  );
}
