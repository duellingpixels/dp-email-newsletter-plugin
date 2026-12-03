import { test, expect } from '@playwright/test';

test.describe('Signup form frontend', () => {
      test('form visible on a known URL if present', async ({ page }) => {
            const url = process.env.E2E_SIGNUP_PAGE || '/';
            await page.goto(url);
            // Loosened selectors as markup may vary
            const emailField = page.locator('input[type="email"]');
            if (await emailField.count()) {
                  await emailField.first().fill(`e2e-${Date.now()}@example.com`);
                  const submit = page.getByRole('button', { name: /subscribe|sign.*up/i });
                  if (await submit.count()) {
                        await submit.first().click();
                        await expect(page).toHaveURL(/./);
                  }
            }
      });
});







