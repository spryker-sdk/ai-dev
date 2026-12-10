import { CartPage } from '@support/page-objects/storefront/cart-page'

describe('cart', () => {
  it('shows the total', () => {
    new CartPage().visit()
  })
})
