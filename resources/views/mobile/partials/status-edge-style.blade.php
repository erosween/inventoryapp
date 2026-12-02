<style>
    .mobile-status-edge {
        display: none;
    }

    @media (max-width: 480px) {
        :root,
        :root body {
            background-color: var(--mobile-status-color);
        }

        /* WebKit samples the opaque viewport edge for its system chrome,
           even when the page has no reported top safe-area inset. */
        .mobile-status-edge {
            display: block;
            position: fixed;
            inset: 0 0 auto;
            height: 12px;
            z-index: 1020;
            background-color: var(--mobile-status-color);
            pointer-events: none;
        }
    }
</style>
