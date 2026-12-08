/**
 * Sneat's marker for the current section: a short indigo bar on the
 * sidebar's right edge, level with the item. Hidden on the icon rail.
 */
export function NavActiveMarker() {
    return (
        <span
            aria-hidden="true"
            className="pointer-events-none absolute top-0 -right-3 h-[2.625rem] w-1 rounded-l-md bg-primary group-data-[collapsible=icon]:hidden"
        />
    );
}
