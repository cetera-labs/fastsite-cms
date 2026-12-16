import { test, expect, loginAsAdmin } from "./support"

// Модель может не ответить по причине, которую редактор не правит: адрес не найден, служба
// занята, ответ пришёл неразбираемым. Такой сбой сервер помечает флагом retry, и панель кладёт
// строку с кнопкой «Повтор» - она шлёт ту же фразу заново. Ответ входа подменяет сценарий,
// поэтому проверка не зависит от того, какая LLM настроена на сайте.
test('сбой модели панель предлагает повторить', async ({ page, errors }) => {
    await loginAsAdmin(page)

    const answer = page.locator("#ai-answer")
    await expect(answer).toBeVisible({ timeout: 15000 })

    const phrase = "найди материалы про отчёт"
    const asks: string[] = []

    await page.route("**/cms/include/action_ai.php", async (route) => {
        const body = route.request().postData() || ""
        // остальные действия (pending, readonly, tools) отдаёт сайт: их подмена сломала бы панель
        if (!body.includes("action=ask")) return route.continue()

        asks.push(decodeURIComponent(body.split("phrase=")[1] || ""))

        if (asks.length === 1) {
            return route.fulfill({
                contentType: "application/json",
                body: JSON.stringify({
                    success: false,
                    tool: "",
                    phrase,
                    retry: true,
                    message: "Модель не ответила: cURL error 6: Could not resolve host: llm.api.cloud.yandex.net",
                }),
            })
        }

        return route.fulfill({
            contentType: "application/json",
            body: JSON.stringify({ success: true, tool: "find_materials", message: "Нашла материал", phrase }),
        })
    })

    await page.locator("#ai-phrase").fill(phrase)
    await page.getByRole("button", { name: "Выполнить" }).click()

    const row = page.locator(".ai-actions", { hasText: "Повтор" }).last()
    await expect(row).toBeVisible({ timeout: 15000 })
    expect(asks).toEqual([phrase])

    await row.getByRole("button", { name: "Повтор" }).click()

    await expect(answer.locator(".ai-msg", { hasText: "Нашла материал" }).last()).toBeVisible({ timeout: 15000 })
    // повторил ту же фразу: редактор её не вводил заново
    await expect.poll(() => asks.length).toBe(2)
    expect(asks[1]).toBe(phrase)

    // строка сыграна: новой кнопки нет, а прежняя погасла - класс отключённой кнопки держит обёртка .x-btn
    await expect(page.locator(".ai-actions", { hasText: "Повтор" })).toHaveCount(1)
    await expect(row.locator(".x-btn").first()).toHaveClass(/x-btn-disabled/)

    expect(errors, "ошибки на панели").toEqual([])
})
