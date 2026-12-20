const { expect } = require('@playwright/test');

module.exports = async function login(page) {
	await page.goto('/wp-login.php');
	// WordPress moves focus to the login field after the page loads.
	await expect(page.locator('#user_login')).toBeFocused();
	await page.fill('#user_login', 'admin');
	await page.fill('#user_pass', 'password');
	await page.press('#user_pass', 'Enter');
	await page.waitForURL('**/wp-admin/**');
};
