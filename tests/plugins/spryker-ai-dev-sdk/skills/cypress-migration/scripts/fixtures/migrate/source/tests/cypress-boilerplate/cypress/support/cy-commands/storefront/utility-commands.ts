Cypress.Commands.add(
  'formatDisplayPrice',
  (price: number, locale?: string): Cypress.Chainable => {
    const intlLocale = (locale ?? String(Cypress.env('LOCALE_NAME'))).replace('_', '-')
    const currency = String(Cypress.env('CURRENCY_CODE'))
    const formattedPrice = new Intl.NumberFormat(intlLocale, {
      style: 'currency',
      currency,
    }).format(price / 100)

    return cy.wrap(formattedPrice)
  }
)
