import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import { Header } from "./header";

vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));

describe("Header menus", () => {
  it("opens Account and Help inside a row that doesn't clip them", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ data: [] }))));
    render(
      <QueryClientProvider client={new QueryClient()}>
        <Header />
      </QueryClientProvider>
    );
    for (const [name, link] of [["Account", "Sign in"], ["Help", "Track your order"]]) {
      await userEvent.click(screen.getByRole("button", { name }));
      const item = screen.getByText(link);
      expect(item).toBeInTheDocument();
      for (let el = item.closest("[role=menu]")?.parentElement; el; el = el.parentElement) {
        expect(el.className).not.toMatch(/overflow-(hidden|auto|clip|x-|y-)/);
      }
    }
    vi.unstubAllGlobals();
  });
});
