import { cleanup, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ActionMenu } from "./action-menu";

function setup(onEdit = vi.fn()) {
  render(
    <div data-testid="clipping-table" style={{ overflow: "hidden" }}>
      <ActionMenu label="Actions for Vase">
        {(close) => (
          <button type="button" onClick={() => { close(); onEdit(); }}>
            Edit
          </button>
        )}
      </ActionMenu>
    </div>
  );
  return onEdit;
}

afterEach(cleanup);

describe("ActionMenu", () => {
  it("opens outside the clipping container and runs the chosen action", async () => {
    const onEdit = setup();
    await userEvent.click(screen.getByRole("button", { name: "Actions for Vase" }));
    const item = screen.getByRole("button", { name: "Edit" });
    expect(screen.getByTestId("clipping-table")).not.toContainElement(item);
    await userEvent.click(item);
    expect(onEdit).toHaveBeenCalledOnce();
    expect(screen.queryByRole("button", { name: "Edit" })).toBeNull();
  });

  it("closes on Escape and on an outside click", async () => {
    setup();
    const trigger = screen.getByRole("button", { name: "Actions for Vase" });
    await userEvent.click(trigger);
    await userEvent.keyboard("{Escape}");
    expect(screen.queryByText("Edit")).toBeNull();
    await userEvent.click(trigger);
    await userEvent.click(document.body);
    expect(screen.queryByText("Edit")).toBeNull();
  });
});
