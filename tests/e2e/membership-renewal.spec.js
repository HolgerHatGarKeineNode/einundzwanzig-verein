import { rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { test, expect, scenario, login } from './support/election.js'

const offset = join(process.env.E2E_STATE_DIR ?? '/nonexistent', 'clock-offset')

test.afterEach(() => rmSync(offset, { force: true }))

async function travelTo(page, berlinTime) {
    const target = new Date(berlinTime)
    writeFileSync(offset, String(Math.round((target.getTime() - Date.now()) / 1000)))
    await page.clock.setSystemTime(target)
}

async function expectNoOverflow(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
}

for (const [device, width, height] of [['mobile', 390, 844], ['desktop', 1440, 900]]) {
    test(`2026 renewal on ${device} keeps Blossom visible through March and links to the unpaid fee`, async ({ page }) => {
        const { member } = scenario('renewal')
        await page.setViewportSize({ width, height })
        await page.clock.install()
        await travelTo(page, '2027-03-31T23:55:00+02:00')
        await login(page, member.secret, '/association/election', '[data-location="election"] button')
        await page.goto('/association/benefits')

        const banner = page.getByRole('heading', { name: /Bitte bezahle deinen Mitgliedsbeitrag für 2027/ })
        const blossom = page.getByLabel('Blossom-Adresse')
        await expect(banner).toBeInViewport()
        await expect(blossom).toHaveValue('https://blossom.einundzwanzig.space')
        await expectNoOverflow(page)
        if (process.env.E2E_SCREENSHOTS) {
            await page.screenshot({ path: join(process.env.E2E_SCREENSHOTS, `verein-review-${device}.png`) })
        }

        await page.getByRole('link', { name: 'Beitrag jetzt bezahlen' }).click()
        await expect(page).toHaveURL(/\/association\/profile#membership-fee$/)
        await expect(page.getByRole('button', { name: /Sats bezahlen/ })).toBeInViewport()
        await expectNoOverflow(page)

        await page.goto('/association/benefits')
        await expect(blossom).toHaveValue('https://blossom.einundzwanzig.space')
        await travelTo(page, '2027-04-01T00:01:00+02:00')
        await page.clock.fastForward(310_000)
        await expect(page.locator('form[action$="/logout"]').first()).toBeAttached()
        await expect(page.getByText('Dienste gesperrt')).toBeVisible()
        await expect(blossom).toHaveCount(0)
        await expect(banner).toHaveCount(0)
    })
}

test('a profile left open on New Year’s Eve shows the renewal and updates the fee without a reload', async ({ page }) => {
    const { member } = scenario('renewal')
    await page.clock.install()
    await travelTo(page, '2026-12-31T23:58:00+01:00')
    await login(page, member.secret, '/association/election', '[data-location="election"] button')
    await page.goto('/association/profile')
    const banner = page.getByRole('link', { name: 'Beitrag jetzt bezahlen' })
    await expect(banner).toHaveCount(0)
    await expect(page.getByText('Aktuelles Jahr bezahlt', { exact: true })).toBeVisible()

    await travelTo(page, '2027-01-01T00:01:00+01:00')
    await page.clock.fastForward(125_000)

    await expect(banner).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Mitgliedsbeitrag 2027', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: /Sats bezahlen/ })).toBeVisible()
    await expect(page.getByText('Aktuelles Jahr bezahlt', { exact: true })).toHaveCount(0)
})
