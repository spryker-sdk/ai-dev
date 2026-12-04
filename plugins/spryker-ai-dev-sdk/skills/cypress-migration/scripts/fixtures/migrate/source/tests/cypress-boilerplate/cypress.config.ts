import { defineConfig } from 'cypress'

const resolveStoreContext = async (env: Record<string, string>) => ({ STORE_NAME: env.STORE_NAME })

export default defineConfig({
  e2e: {
    async setupNodeEvents(on, config) {
      Object.assign(config.env, await resolveStoreContext(config.env))
      return config
    },
  },
})
