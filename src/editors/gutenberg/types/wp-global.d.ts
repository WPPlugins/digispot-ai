declare global {
    interface WPDataSelect {
        getCurrentPostId: () => number;
    }

    interface WPData {
        select: (store: string) => WPDataSelect;
        dispatch: (store: string) => any;
    }

    interface WP {
        data: WPData;
    }

    const wp: WP;
}

export { };