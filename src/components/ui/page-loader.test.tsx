import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { PageLoader } from "./page-loader";

describe("PageLoader", () => {
  it("shows the feather with the label, not the old letter badge", () => {
    render(<PageLoader label="Loading Atelier" />);
    expect(screen.getByRole("status")).toHaveTextContent("Loading Atelier");
    expect(screen.getByTestId("loader-feather")).toHaveClass("atelier-feather");
    expect(screen.queryByText("A")).toBeNull();
  });
});
