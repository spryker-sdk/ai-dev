export class CartPage {
  visit(): void {
    cy.visit(Cypress.env('STOREFRONT_URL') + '/cart')
  }
}
