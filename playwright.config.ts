import { defineConfig, devices } from '@playwright/test';

const port = Number(process.env.E2E_PORT ?? 8001);
// « localhost » et non une adresse IP : les clés d'accès (WebAuthn) exigent un nom de domaine.
export const baseURL = `http://localhost:${port}`;

/** Environnement e2e : base dédiée, données de démonstration et canaris, aucun secret réel. */
export const e2eEnv: Record<string, string> = {
  APP_ENV: 'e2e',
  APP_DEBUG: 'false',
  APP_URL: baseURL,
  DB_DATABASE: process.env.E2E_DB_DATABASE ?? 'entretemps_e2e',
  SESSION_SECURE_COOKIE: 'false',
  LOG_LEVEL: 'warning',
  // Une seule connexion pour toute la suite (global-setup) : elle dure plus de 10 minutes, la confirmation
  // récente expirait avant les derniers écrans protégés. L'expiration réelle (600 s) est couverte par les essais PHP.
  AUTH_PASSWORD_TIMEOUT: '7200',
  // La suite ouvre plus de 20 sessions de carte par minute depuis la même adresse.
  CARD_SESSION_PER_MINUTE: '1000',
  // Mon carnet (lot 3b) : activé pour les essais ; e-mails écrits dans storage/logs/e2e-mail.log, jamais envoyés.
  GUEST_NOTEBOOK: 'true',
  GUEST_LINKS_PER_MINUTE: '1000',
  GUEST_LOGINS_PER_MINUTE: '1000',
  // Lot 9D : « Demander au sommelier » (moteur simulé) activé pour les essais.
  GUEST_AI_ADVISOR: 'true',
  GUEST_AI_PER_DAY: '100000',
  MAIL_MAILER: 'log',
  MAIL_LOG_CHANNEL: 'mail_e2e',
};

// En local, Chrome installé ; en CI, navigateurs Playwright (`npx playwright install`).
const chromeChannel = process.env.CI ? {} : { channel: 'chrome' as const };

export default defineConfig({
  testDir: 'tests/e2e',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: [['list'], ['html', { open: 'never', outputFolder: 'storage/e2e-report' }]],
  globalSetup: './tests/e2e/global-setup.ts',
  outputDir: 'storage/e2e-results',
  use: { baseURL, screenshot: 'on', trace: 'retain-on-failure' },
  projects: [
    { name: 'iphone', use: { ...devices['iPhone 13'], ...(process.env.CI ? {} : { browserName: 'chromium', ...chromeChannel }) } },
    { name: 'android', use: { ...devices['Pixel 7'], ...chromeChannel } },
    { name: 'desktop', use: { ...devices['Desktop Chrome'], ...chromeChannel } },
  ],
  webServer: {
    command: `php artisan serve --host=127.0.0.1 --port=${port}`,
    url: `http://127.0.0.1:${port}/up`,
    reuseExistingServer: false,
    env: e2eEnv,
    timeout: 60_000,
  },
});
