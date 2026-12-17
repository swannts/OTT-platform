'use client';

import React, { useState, useEffect, Suspense } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { useAuth } from '@/context/AuthContext';
import { Lock, Mail, ArrowRight, Eye, EyeOff } from 'lucide-react';
import Logo from '@/components/layout/Logo';
import { useLocaleText } from '@/providers';

function safeInternalRedirect(candidate: string, origin: string): string {
  try {
    const destination = new URL(candidate, origin);
    if (destination.origin !== origin) return '/';
    return `${destination.pathname}${destination.search}${destination.hash}`;
  } catch {
    return '/';
  }
}

function LoginFormContent() {
  const tr = useLocaleText();
  const router = useRouter();
  const searchParams = useSearchParams();
  const redirect = searchParams?.get('redirect') || '/';
  const { login, user, isLoading } = useAuth();

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);

  // If already authenticated, redirect
  useEffect(() => {
    if (!isLoading && user) {
      router.replace(safeInternalRedirect(redirect, window.location.origin));
    }
  }, [user, isLoading, redirect, router]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setIsSubmitting(true);
    try {
      await login({ email, password });
      router.replace(safeInternalRedirect(redirect, window.location.origin));
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Invalid email or password.');
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="min-h-screen pt-24 pb-24 px-4 flex items-center justify-center bg-[#090B0D]">
      <div className="w-full max-w-md bg-[#101318] p-7 sm:p-9 rounded-xl space-y-6 border border-white/[0.08]">
        <div className="text-center space-y-2 pt-1">
          <Link href="/" className="inline-block">
            <Logo />
          </Link>
          <h1 className="text-2xl font-bold text-[#F5F5F5] tracking-tight mt-2">
            {tr("Welcome Back")}</h1>
          <p className="text-xs text-[#A7ADB8]">
            {tr("Sign in to continue watching on tihd.tv")}</p>
        </div>

        {error && (
          <div className="bg-red-500/10 border border-red-500/30 text-red-400 text-xs p-3.5 rounded-xl flex items-center space-x-2 animate-shake">
            <span className="w-1.5 h-1.5 rounded-full bg-red-400 flex-shrink-0" />
            <p className="flex-1">{error}</p>
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label className="text-xs font-semibold text-gray-300 block mb-1.5">
              {tr("Email Address")}</label>
            <div className="relative group">
              <input
                type="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder={tr("name@example.com")}
                className="w-full bg-white/[0.04] hover:bg-white/[0.06] focus:bg-[#080d14] border border-white/10 focus:border-[#E5B869]/70 focus:ring-1 focus:ring-[#E5B869]/40 rounded-xl px-4 py-3 pl-10 text-[#F5F5F5] text-sm placeholder-gray-500 transition-all duration-200 outline-none"
              />
              <Mail className="w-4 h-4 text-gray-400 group-focus-within:text-[#E5B869] absolute left-3.5 top-3.5 pointer-events-none transition-colors" />
            </div>
          </div>

          <div>
            <div className="flex items-center justify-between mb-1.5">
              <label className="text-xs font-semibold text-gray-300 block">{tr("Password")}</label>
            </div>
            <div className="relative group">
              <input
                type={showPassword ? 'text' : 'password'}
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="••••••••"
                className="w-full bg-white/[0.04] hover:bg-white/[0.06] focus:bg-[#080d14] border border-white/10 focus:border-[#E5B869]/70 focus:ring-1 focus:ring-[#E5B869]/40 rounded-xl px-4 py-3 pl-10 pr-10 text-[#F5F5F5] text-sm placeholder-gray-500 transition-all duration-200 outline-none"
              />
              <Lock className="w-4 h-4 text-gray-400 group-focus-within:text-[#E5B869] absolute left-3.5 top-3.5 pointer-events-none transition-colors" />
              <button
                type="button"
                onClick={() => setShowPassword(!showPassword)}
                className="absolute right-3.5 top-3.5 text-gray-400 hover:text-white transition-colors cursor-pointer"
                aria-label={showPassword ? 'Hide password' : 'Show password'}
              >
                {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
              </button>
            </div>
          </div>

          <button
            type="submit"
            disabled={isSubmitting}
            className="w-full bg-[#E5B45F] hover:bg-[#F2C778] disabled:opacity-50 text-[#090B0D] font-bold py-3.5 min-h-[44px] rounded-lg transition-colors flex items-center justify-center space-x-2 text-sm cursor-pointer mt-2"
          >
            <span>{isSubmitting ? 'Signing in...' : 'Sign In'}</span>
            <ArrowRight className="w-4 h-4" />
          </button>
        </form>

        <div className="text-center text-xs text-[#A7ADB8] pt-1">
          {tr("Don't have an account?")}{' '}
          <Link href="/register" className="text-[#E5B45F] hover:text-[#F2C778] font-semibold transition-colors hover:underline">
            {tr("Sign up now")}</Link>
        </div>
      </div>
    </div>
  );
}

export default function LoginPage() {
  const tr = useLocaleText();
  return (
    <Suspense fallback={<div className="min-h-screen pt-32 text-center text-white">{tr("Loading...")}</div>}>
      <LoginFormContent />
    </Suspense>
  );
}
