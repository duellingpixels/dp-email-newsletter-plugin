import { Page, expect } from '@playwright/test';

export async function adminLogin(page: Page, opts?: { username?: string; password?: string }) {
      const username = process.env.E2E_ADMIN_USER || opts?.username || 'admin';
      const password = process.env.E2E_ADMIN_PASS || opts?.password || 'password';
      await page.goto('/wp-login.php');
      await page.fill('#user_login', username);
      await page.fill('#user_pass', password);
      await page.click('#wp-submit');
      await expect(page).toHaveURL(/wp-admin/);
}

export async function gotoAdmin(page: Page, path: string) {
      await page.goto(`/wp-admin/${path}`);
}







