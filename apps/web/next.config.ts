import type { NextConfig } from "next";

type ImageRemotePattern = {
  protocol?: "http" | "https";
  hostname: string;
  port?: string;
};

function buildRemotePatterns(): ImageRemotePattern[] {
  const patterns: ImageRemotePattern[] = [];
  const seen = new Set<string>();

  const addPattern = (pattern: ImageRemotePattern) => {
    const key = `${pattern.protocol ?? ""}|${pattern.hostname}|${pattern.port ?? ""}`;
    if (seen.has(key)) return;
    seen.add(key);
    patterns.push(pattern);
  };

  if (process.env.NODE_ENV !== "production") {
    addPattern({ protocol: "http", hostname: "127.0.0.1", port: "8000" });
    addPattern({ protocol: "http", hostname: "localhost", port: "8000" });
    addPattern({ protocol: "http", hostname: "127.0.0.1" });
    addPattern({ protocol: "http", hostname: "localhost" });
  }

  for (const rawUrl of [
    process.env.NEXT_PUBLIC_API_URL,
    process.env.NEXT_PUBLIC_SITE_URL,
    process.env.NEXT_PUBLIC_ASSET_URL,
  ]) {
    if (!rawUrl) continue;
    try {
      const parsed = new URL(rawUrl);
      const protocol = parsed.protocol.replace(":", "");
      if (protocol !== "http" && protocol !== "https") continue;
      if (!parsed.hostname) continue;
      addPattern({
        protocol,
        hostname: parsed.hostname,
        ...(parsed.port ? { port: parsed.port } : {}),
      });
    } catch {
      // Ignore invalid URL env values
    }
  }

  return patterns;
}

const nextConfig: NextConfig = {
  allowedDevOrigins: ['127.0.0.1'],
  experimental: {
    agentUpgrade: "security",
  },
  transpilePackages: ['@videojs/react', '@videojs/hlsjs-video', 'video.js'],
  images: {
    remotePatterns: buildRemotePatterns(),
  },
  async headers() {
    return [
      {
        source: '/(.*)',
        headers: [
          { key: 'X-Content-Type-Options', value: 'nosniff' },
          { key: 'X-Frame-Options', value: 'SAMEORIGIN' },
          { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
          { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=()' },
        ],
      },
      {
        source: '/branding/:path*',
        headers: [
          { key: 'Cache-Control', value: 'public, max-age=86400, stale-while-revalidate=604800' },
        ],
      },
    ];
  },
};

export default nextConfig;
