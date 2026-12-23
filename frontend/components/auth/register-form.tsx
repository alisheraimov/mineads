"use client";

import Link from "next/link";
import { useRouter } from "@/lib/navigation";
import { FormEvent, useState } from "react";
import { Loader2 } from "lucide-react";

import { AuthDivider, AuthError, AuthField, AuthForm, AuthIntro, AuthSubmit, GoogleMark } from "@/components/auth/auth-shell";
import { PasswordInput } from "@/components/auth/password-input";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PrimaryButton } from "@/components/ui/primary-button";
import { googleRedirectUrl, register, setToken } from "@/lib/auth";

export function RegisterForm() {
  const router = useRouter();
  const [error, setError] = useState("");
  const [isSubmitting, setIsSubmitting] = useState(false);

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const password = String(form.get("password") ?? "");
    setError("");
    setIsSubmitting(true);

    try {
      const response = await register({
        email: String(form.get("email") ?? ""),
        password,
        password_confirmation: password,
      });
      setToken(response.token);
      router.push(`/verify-email?email=${encodeURIComponent(response.user.email)}`);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Unable to create account.");
    } finally {
      setIsSubmitting(false);
    }
  }

  return (
    <div className="flex w-full max-w-[360px] flex-col gap-6">
      <AuthIntro title="Create your account" description="Get started with VoxelAds." />
      <Button asChild variant="outline" className="h-10 w-full">
        <a href={googleRedirectUrl()}>
          <GoogleMark />
          Continue with Google
        </a>
      </Button>
      <AuthDivider />
      <AuthForm onSubmit={handleSubmit}>
        <AuthField>
          <Label htmlFor="email">Email</Label>
          <Input
            id="email"
            name="email"
            type="email"
            autoComplete="email"
            placeholder="you@example.com"
            required
          />
        </AuthField>
        <AuthField>
          <Label htmlFor="password">Password</Label>
          <PasswordInput
            id="password"
            name="password"
            autoComplete="new-password"
            minLength={8}
            placeholder="Create a password"
            required
          />
        </AuthField>
        <AuthError message={error} />
        <AuthSubmit>
          <PrimaryButton className="h-10 w-full" disabled={isSubmitting} type="submit">
            {isSubmitting ? <Loader2 className="animate-spin" aria-hidden="true" /> : null}
            Create account
          </PrimaryButton>
        </AuthSubmit>
      </AuthForm>

      <p className="text-center text-xs leading-5 text-muted-foreground">
        By creating an account, you agree to the <Link className="underline" href="/terms">Terms of Service</Link> and <Link className="underline" href="/rules">Advertising & Server Rules</Link>. Read our <Link className="underline" href="/privacy">Privacy Policy</Link>.
      </p>

      <p className="text-center text-sm leading-5 text-muted-foreground">
        Already have an account?{" "}
        <Link className="font-medium text-foreground" href="/login">
          Sign in
        </Link>
      </p>
    </div>
  );
}
