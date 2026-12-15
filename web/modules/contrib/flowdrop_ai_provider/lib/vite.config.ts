import { defineConfig } from "vite";
import { svelte } from "@sveltejs/vite-plugin-svelte";

export default defineConfig({
  plugins: [
    svelte({
      compilerOptions: {
        css: "injected",
      },
    }),
  ],
  build: {
    lib: {
      entry: "src/main.ts",
      name: "FlowDropAiProvider",
      formats: ["iife"],
      fileName: () => "ai-prompt-field.js",
    },
    outDir: "build",
    emptyOutDir: true,
    minify: "terser",
    terserOptions: {
      compress: {
        drop_console: true,
      },
    },
    rollupOptions: {
      output: {
        assetFileNames: "ai-prompt-field[extname]",
      },
    },
  },
});
