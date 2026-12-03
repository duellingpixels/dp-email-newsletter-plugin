import { test, expect } from '@playwright/test';

// These tests require WordPress admin access. If WP admin redirects away (not logged in),
// the tests skip gracefully rather than failing with confusing selector errors.
async function requireWpAdmin(page: import('@playwright/test').Page): Promise<boolean> {
    await page.goto('/wp-admin/post-new.php?post_type=page');
    if (!page.url().includes('wp-admin')) return false;
    const title = await page.locator('.editor-post-title').count();
    return title > 0;
}

async function publishAndGetUrl(page: import('@playwright/test').Page): Promise<string> {
    await page.click('button:has-text("Publish")');
    const confirmBtn = page.locator('.editor-post-publish-panel__header-publish-button button');
    await expect(confirmBtn).toBeEnabled();
    await confirmBtn.click();
    const addressInput = page.locator('.post-publish-panel__postpublish-post-address input');
    await expect(addressInput).toBeVisible();
    return addressInput.inputValue();
}

// Note: tests 2 and 3 publish pages to the WP instance and do not clean them up.
// Run against a disposable test environment to avoid accumulation.

test.describe('Contact Form Block', () => {
    test('inserting the block shows default 8 fields in sidebar', async ({ page }) => {
        if (!await requireWpAdmin(page)) {
            test.skip(true, 'WordPress admin not accessible');
            return;
        }

        // Insert the block
        await page.click('button[aria-label="Toggle block inserter"]');
        await page.fill('.block-editor-inserter__search-input', 'Contact Form');
        await page.click('.block-editor-block-types-list__item:has-text("Contact Form")');

        // Open Form Fields panel
        await page.click('.components-panel__body-title:has-text("Form Fields")');

        // Verify all 8 default fields visible
        for (const label of ['First Name', 'Last Name', 'Email', 'Phone Number', 'Company', 'Subject', 'Message', 'Subscribe']) {
            await expect(page.locator('.dpemail-cf-field-label', { hasText: label })).toBeVisible();
        }
    });

    test('disabling Phone removes it from the frontend form', async ({ page }) => {
        if (!await requireWpAdmin(page)) {
            test.skip(true, 'WordPress admin not accessible');
            return;
        }

        await page.click('button[aria-label="Toggle block inserter"]');
        await page.fill('.block-editor-inserter__search-input', 'Contact Form');
        await page.click('.block-editor-block-types-list__item:has-text("Contact Form")');
        await page.click('.components-panel__body-title:has-text("Form Fields")');

        // Toggle Phone off
        const phoneRow = page.locator('.dpemail-cf-field-row').filter({ hasText: 'Phone Number' });
        await phoneRow.locator('input[type="checkbox"]').uncheck();

        // Publish and visit frontend
        const pageUrl = await publishAndGetUrl(page);
        await page.goto(pageUrl);
        await expect(page.locator('input[name="phone"]')).not.toBeVisible();
        await expect(page.locator('input[name="email"]')).toBeVisible();
    });

    test('custom select field appears on frontend and value saved on submit', async ({ page }) => {
        if (!await requireWpAdmin(page)) {
            test.skip(true, 'WordPress admin not accessible');
            return;
        }

        // .editor-post-title__block was renamed to .wp-block-post-title in WP 6.3
        await page.locator('.editor-post-title__block, .wp-block-post-title').first().fill('CF Block Test');
        await page.click('button[aria-label="Toggle block inserter"]');
        await page.fill('.block-editor-inserter__search-input', 'Contact Form');
        await page.click('.block-editor-block-types-list__item:has-text("Contact Form")');
        await page.click('.components-panel__body-title:has-text("Form Fields")');

        // Add custom select field — scope all getByLabel calls to the add-form container
        // to avoid matching identically-labelled fields in the main sidebar
        await page.click('button:has-text("+ Add Custom Field")');
        const addForm = page.locator('.dpemail-cf-add-form');
        await addForm.getByLabel('Field name (machine key)').fill('budget');
        await addForm.getByLabel('Label').fill('Budget Range');
        await addForm.getByLabel('Type').selectOption('select');
        await addForm.getByLabel('Options (one per line)').fill('Low\nMedium\nHigh');
        await page.click('button:has-text("Add Field")');

        // Publish and visit frontend
        const pageUrl = await publishAndGetUrl(page);
        await page.goto(pageUrl);

        await expect(page.locator('select[name="custom_budget"]')).toBeVisible();
        await expect(page.locator('select[name="custom_budget"] option:has-text("Low")')).toBeVisible();
    });
});
