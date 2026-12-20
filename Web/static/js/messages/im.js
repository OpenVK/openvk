//import { getMaxMessageLength, getMaxMessageTotalLength, countMessageChars, truncateMessageChars, splitMessageText, isMessageTooLong } from './limits.js';
const { getMaxMessageLength, getMaxMessageTotalLength, countMessageChars, truncateMessageChars, splitMessageText, isMessageTooLong } = await es6import_Im(import.meta.url, './limits.js');
//import { ChatGeneralForm } from './components/messages.js';
const { ChatGeneralForm } = await es6import_Im(import.meta.url, './components/messages.js');
//import { FastChatsBar, FastChatsWindow } from './components/extra.js';
const { FastChatsRoot } = await es6import_Im(import.meta.url, './components/fastchats.js');
//import { EventHandler } from './events.js';
const { EventHandler } = await es6import_Im(import.meta.url, './events.js');
//import { Messenger, MessengerPage, ContactPage, ChatTopicPreviewPage } from './pages/messenger.js';
const { Messenger, MessengerPage, ContactPage, ChatTopicPreviewPage } = await es6import_Im(import.meta.url, './pages/messenger.js');
//import { Conversations, ConversationsPage } from './pages/conversations.js';
const { Conversations, ConversationsPage, Conversation } = await es6import_Im(import.meta.url, './pages/conversations.js');
//import { Friends, FriendsPage } from './pages/friends.js';
const { Friends, FriendsPage } = await es6import_Im(import.meta.url, './pages/friends.js');
const { SearchPage } = await es6import_Im(import.meta.url, './pages/search.js');
const { ImportantPage } = await es6import_Im(import.meta.url, './pages/important.js');
const { ChatInvitePreviewPage } = await es6import_Im(import.meta.url, './pages/invite.js');
const { MaterialsPage } = await es6import_Im(import.meta.url, './pages/materials.js');
//import { IMTab, IMPage } from './pages/page.js';
const { IMTab, IMPage } = await es6import_Im(import.meta.url, './pages/page.js');
//import { TabBar } from './components/common.js';
const { TabBar } = await es6import_Im(import.meta.url, './components/common.js');
//import { html, render as preactRender } from './components/render.js';
const { html, render } = await es6import_Im(import.meta.url, './components/render.js');
const { imLog, isImVerboseLogging } = await es6import_Im(import.meta.url, './logger.js');

const preactRender = render;
//const tr = window.tr;
//const u = window.u;

export { imLog, isImVerboseLogging };

export function isImWarningRemoved() {
    return localStorage.getItem("tw.im.remove_warning") === "1" || localStorage.getItem("im.remove_warning") === "1";
}

export function isVerboseLogging() {
    return isImVerboseLogging();
}

export class InstantMessagesAndRelated {
    constructor(group_id = null) {
        this.tabs = [];
        this.selectedTabId = null;

        this.header = new YellowHeader();
        this.root = null;

        this.usage_type = "current_user";
        this.usage_id = null;
        this.report_data = null;

        //this.current = new Currentness(this);
        this.cached_profiles = new ProfilesCache();
        this.event_handler = new EventHandler(this);
        this.state = new IMState(this, group_id);

        this.log = imLog;
        this.isReady = false;
        this.is_initing = false;
        this.conversations = new Conversations(this);
        this.messenger = new Messenger(this);
        this.friends = new Friends();

        this.fastChats = new FastChats();
    }

    get is_ready() {
        return this.isReady;
    }

    async waitLoad(timeoutMs = 15000) {
        return new Promise(resolve => {
            const start = Date.now();
            const check = () => {
                if (this.isReady == true || Date.now() - start >= timeoutMs) {
                    if (this.isReady != true) {
                        imLog("waitLoad timed out, forcing isReady");
                        this.isReady = true;
                    }
                    resolve();
                } else {
                    setTimeout(check, 100);
                }
            };
            check();
        });
    }

    async init(do_init = true, ignore_initless = false) {
        if (this.is_initing == true || this.isReady == true) {
            return;
        }

        if (!isImWarningRemoved() && !ignore_initless) {
            imLog("Init skipped: agreement (im.remove_warning) is not accepted");
            return;
        }

        // иначе будут лишние запросы
        try {
            if (window.openvk && window.openvk.current_id == 0) {
                this.isReady = true;
                return;
            }

            if (!ignore_initless) {
                if (window.openvk.disable_ajax == 1 || Number(localStorage.getItem('ux.disable_ajax_routing') ?? 0) == 1 || Number(localStorage.getItem('tw.im.disable_messenger') ?? 0) == 1) {
                    if (location.pathname != "/im") {
                        this.isReady = true;
                        return;
                    }
                }
            }
            if (!do_init) {
                return;
            }
        } catch (e) {
            console.error(e);
        }

        this.is_initing = true;
        imLog("IM | Init", this.state);

        try {
            if (window.OVKAPI == null) {
                await new Promise((resolve) => setTimeout(resolve, 1000));
            }

            await this.state._loadCurrent();

            try {
                await this.conversations.loadNext(this);
            } catch (e) {
                fastError(String(e));
            }

            if (this.lp) {
                this.lp.stop();
            }

            this.lp = new LongPollConnection(this);
            await this.lp.create(Math.abs(this.state.group_id));
            this.lp.listen();

            this.state._updateCounter(this.lp.getFirstCounter());
        } catch (e) {
            console.error("IM | Init failed:", e);
        } finally {
            this.isReady = true;
            this.is_initing = false;
            imLog("Inited");

            setTimeout(async () => {
                const skeleton = document.querySelector("#load_skeleton");
                if (skeleton) {
                    imLog("Init finished but #load_skeleton still present, recovering conversations page");
                    const pageContent = document.querySelector(".page_content");
                    if (this.state.is_opened && pageContent) {
                        if (!pageContent.querySelector("#im_container")) {
                            await InstantMessagesAndRelated.insertIn(pageContent);
                        } else {
                            this.rewriteTabs(pageContent);
                            await this.openTabByName("conversations");
                        }
                    }
                    this.state.removeLoadSkeleton(pageContent);
                    document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
                }
            }, 100);
        }
    }

    static async insertAsReport(container, data) {
        return await InstantMessagesAndRelated.insertIn(container, null, false, true, data);
    }

    static async insertIn(container, as = null, fastchat = false, rewrite_tabs = true, report_data = null, clear = true, force_switch = false) {
        if (!container) return null;

        if (clear) {
            try {
                container.querySelector("#im_container")?.remove();
            } catch(e){}
            if (!fastchat && !container.querySelector("#load_skeleton")) {
                container.insertAdjacentHTML("afterbegin", `
                    <div id="load_skeleton" class="im_page_loader">
                        <img src="/assets/packages/static/openvk/img/loading_mini.gif" alt="..." />
                    </div>
                `);
            }
        }
        if (!InstantMessagesAndRelated._insertPromises) {
            InstantMessagesAndRelated._insertPromises = new Map();
        }
        const isPageContent = container.classList?.contains('page_content') || container === document.querySelector('.page_content');
        const containerKey = isPageContent ? 'page_content' : container;
        if (InstantMessagesAndRelated._insertPromises.has(containerKey)) {
            imLog("insertIn already in flight for container, reusing promise");
            return await InstantMessagesAndRelated._insertPromises.get(containerKey);
        }

        const insertPromise = (async () => {
            if ((!window.openvk || window.openvk.current_id == 0) && report_data == null) {
                const skeleton = container ? container.querySelector("#load_skeleton") : null;
                if (skeleton) skeleton.remove();
                document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
                return null;
            }

            const prevVariant = window.im;
            const prevGroupId = prevVariant?.state?.group_id != null ? Number(prevVariant.state.group_id) : null;
            const targetGroupId = as != null ? Number(as) : null;
            const isAccountSwitch = force_switch || (prevVariant != null && prevGroupId !== targetGroupId);

            let self = as != null ? window.im_variants.getForGroup(Number(as)) : window.im_variants.getCurrentUser();
            const b = new URL(location.href);

            if (isAccountSwitch) {
                imLog("IM | Account switch detected from", prevGroupId, "to", targetGroupId);

                if (prevVariant && prevVariant !== self && typeof prevVariant.clearDialogsCache === 'function') {
                    prevVariant.clearDialogsCache();
                }

                if (self && typeof self.clearDialogsCache === 'function') {
                    self.clearDialogsCache();
                }

                b.searchParams.delete("sel");
                b.searchParams.delete("joinByTopic");
                b.searchParams.delete("join");
                b.searchParams.delete("invite");
                b.searchParams.delete("act");
                b.searchParams.delete("msgid");
                b.searchParams.delete("msg_id");
                b.searchParams.delete("msg");

                if (as != null) {
                    b.searchParams.set("as", String(as));
                } else {
                    b.searchParams.delete("as");
                }

                if (!fastchat) {
                    try {
                        history.replaceState({ 'from_messenger': 1 }, null, b.toString());
                    } catch (e) { }
                }
            }

            if (!isImWarningRemoved() && report_data == null) {
                if (fastchat) {
                    return null;
                }

                const accepted = await self._showAgreement();
                if (!accepted) {
                    const skeleton = container ? container.querySelector("#load_skeleton") : null;
                    if (skeleton) skeleton.remove();
                    document.querySelectorAll("#load_skeleton").forEach(el => el.remove());

                    if (container) {
                        const titleText = tr('messages_agreement_declined_title');
                        const descText = tr('messages_agreement_declined');
                        const btnText = tr('messages_agreement_accept_btn');

                        container.innerHTML = `
                            <div class="container_gray messages-agreement-container">
                                <div class="messages-agreement-box">
                                    <img src="/assets/packages/static/openvk/img/oof.apng" class="messages-agreement-img" />
                                    <h3 class="messages-agreement-title">${escapeHtml(titleText)}</h3>
                                    <span class="messages-agreement-desc">
                                        ${escapeHtml(descText)}
                                    </span>
                                    <button class="button messages-agreement-btn" id="_im_accept_agreement_btn">${escapeHtml(btnText)}</button>
                                </div>
                            </div>
                        `;

                        const acceptBtn = container.querySelector("#_im_accept_agreement_btn");
                        if (acceptBtn) {
                            acceptBtn.onclick = async () => {
                                acceptBtn.classList.add("lagged");
                                container.innerHTML = `
                                    <div id="load_skeleton" class="im_page_loader">
                                        <img src="/assets/packages/static/openvk/img/loading_mini.gif" alt="..." />
                                    </div>
                                `;
                                await InstantMessagesAndRelated.insertIn(container, as, fastchat, rewrite_tabs, report_data);
                            };
                        }
                    }

                    return null;
                }
            }

            if (report_data != null) {
                self.report_data = report_data;
            }

            if (as != null) {
                imLog("?as= detected", as);
                window.im_variants.set(self);
                if (!self.isReady) { await self.init(); }

                b.searchParams.set("as", String(as));
            } else {
                window.im_variants.set(self);
                if (!self.isReady) { await self.init(true, report_data != null); }

                b.searchParams.delete("as");
            }

            self.state.isFastchat = fastchat;
            await self.waitLoad();

            imLog("Insert in", container, "fastchat:", fastchat);

            if (!fastchat && self.state.is_compact_mode_enabled) {
                u("#page_layout").attr("style", "width: 968px;")
            }

            if (!container.querySelector("#im_container")) {
                const node = u(`<div id="im_container"><div id="im_page_tabs"></div><div id="im_page_containers"></div></div>`);
                if (!fastchat) { node.addClass("at_page"); }
                if (!fastchat && self.state.is_compact_mode_enabled == true) { node.addClass("compact"); }

                container.insertAdjacentHTML("beforeend", node.last().outerHTML);
            }

            if (rewrite_tabs == true) {
                self.rewriteTabs(container);
            }

            try {
                await self.state._checkSel(b);
            } catch (e) {
                console.error(e);
            }

            try {
                self.state._changeHeight(self.root);
            } catch (e) {
                console.error(e);
            }

            try {
                self.state.removeLoadSkeleton(container);
                document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
            } catch (e) {
                console.error(e);
            }

            return self;
        })();

        InstantMessagesAndRelated._insertPromises.set(containerKey, insertPromise);
        try {
            return await insertPromise;
        } finally {
            InstantMessagesAndRelated._insertPromises.delete(containerKey);
        }
    }

    _showAgreement() {
        return new Promise((resolve, reject) => {
            const msg = new CMessageBox({
                title: tr('confirmation'),
                body: `
                    <p>${tr("messages_agreement_1")}</p>
                    <ul>
                        <li>${tr("messages_agreement_2")}</li>
                        <li>${tr("messages_agreement_3")}</li>
                        <li>${tr("messages_agreement_4")}</li>
                        <li>${tr("messages_agreement_5")}</li>
                    </ul>
                `,
                close_on_buttons: false,
                unique_name: 'agreement',
                buttons: [tr('cancel'), tr('ok')],
                callbacks: [() => {
                    msg.close();
                    resolve(false);
                }, () => {
                    localStorage.setItem("tw.im.remove_warning", "1");
                    localStorage.setItem("im.remove_warning", "1");
                    msg.close();
                    resolve(true);
                }]
            });
        });
    }

    rewriteTabs(container) {
        if (!container) return;
        const oldRoot = this.root ? this.root : null;
        this.root = container.querySelector("#im_container");

        this.tabs.forEach(item => {
            try {
                if (this.root == oldRoot && item.render_class && item.render_class.container && item.render_class.container.isConnected) {
                    return;
                }
                imLog("rewriteTabs root:", this.root, oldRoot);
                item.render_class.changeContainer(this.root);
                item.render();
            } catch (e) {
                console.error(e);
            }
        });

        if (this.tabs.length > 0) {
            const activeIdx = (this.selectedTabId >= 0 && this.selectedTabId < this.tabs.length) ? this.selectedTabId : 0;
            this.selectTab(activeIdx);
        }
    }

    updateTabs() {
        this._renderTabBar();
    }

    _toCGF(obj) {
        return new ChatGeneralForm(obj);
    }

    _renderTabBar() {
        if (!this.root) return;

        let wrap = this.root.querySelector('#im_page_tabs');
        if (!wrap) {
            wrap = document.createElement('div');
            wrap.id = 'im_page_tabs';
            this.root.insertAdjacentElement('afterbegin', wrap);
        }

        preactRender(html`
        <${TabBar}
            tabs=${this.getVisibleTabs()}
            activeTab=${this.getSelectedTab()}
            onTabSelect=${(id) => this.selectTab(id)}
        />
        `, wrap);
    }

    async selectTab(tab) {
        let _tab = null;
        if (typeof tab === "string") {
            const found = this.tabs.find(t => t.getPageId() == tab);
            tab = found ? this.tabs.indexOf(found) : -1;
        } else if (typeof tab !== "number") {
            tab = this.tabs.indexOf(tab);
        }

        if (tab < 0 || tab >= this.tabs.length) {
            imLog("selectTab: invalid tab index " + tab);
            return;
        }

        imLog("Selected tab " + tab);

        let oldId = 0;
        try {
            oldId = this.getSelectedTab().getId();
        } catch(e) {console.error(e);}
        this.state._toggleScrollMode(false);

        this.selectedTabId = tab;
        if (!this.root || !this.root.isConnected) {
            this.root = document.querySelector("#im_container");
        }
        if (this.root) {
            this.root.querySelectorAll("#im_page_containers .im_page").forEach(item => {
                imLog("Hide tab", item);
                item.classList.add("hidden");
            });
        }
        try {
            _tab = this.tabs[tab];
            if (!_tab) return;
            this.tabs.forEach(item => {
                if (_tab != item && item.shouldClose()) {
                    imLog("Closed tab", item);
                    item.close();
                }
            });
            this.selectedTabId = this.tabs.indexOf(_tab);

            if (_tab.isDisablesScroll()) { this.state._toggleScrollMode(true); }

            _tab.updateHeader(this.header);
            _tab.render_class.updUrl();

            const b = this.root ? this.root.querySelector(`#im_page_containers .im_page[data-id="${_tab.getId()}"]`) : null;
            if (!b && this.root) {
                imLog("Tab not found, inserting again", _tab);
                const pageContainers = this.root.querySelector("#im_page_containers");
                if (pageContainers) {
                    pageContainers.insertAdjacentHTML("beforeend", `
                        <div class="im_page" data-id="${_tab.getId()}"></div>
                    `);
                    _tab.render_class.container = this.root.querySelector(`.im_page[data-id="${_tab.getId()}"]`);
                    await _tab.render();
                }
            } else if (b && _tab.render_class && (_tab.render_class.container !== b || !_tab.render_class.container.isConnected)) {
                _tab.render_class.container = b;
                await _tab.render();
            }

            imLog("Show tab", _tab);
            if (this.root) {
                console.log("IM | Diff: ", _tab.getId(), oldId)
                //if (_tab.getId() != oldId) {
                _tab.showTab(this.root);
                //}
            }

            if (this.state.is_compact_mode_enabled && _tab.getPageId() === "conversations") {
                const messengerTab = this.tabs.find(t => t.getPageId() === "messenger");
                if (messengerTab && messengerTab.render_class && messengerTab.render_class.container) {
                    messengerTab.render_class.container.classList.remove("hidden");
                    if (typeof messengerTab.render_class.showHook === "function") {
                        messengerTab.render_class.showHook();
                    }
                }
            }
        } catch (e) {
            console.error(e);
        }

        try {
            _tab.render_class.updTitle();
        } catch (e) {
            console.error(e);
        }

        this.updateTabs();
    }

    async openTabByName(tab, check_existing = true, options = {}) {
        if (!this._openTabPromises) {
            this._openTabPromises = new Map();
        }

        let optStr = "";
        try {
            optStr = JSON.stringify(options || {});
        } catch (e) {}
        const tabKey = String(tab) + ":" + String(check_existing) + ":" + optStr;

        if (this._openTabPromises.has(tabKey) && !options?.force) {
            imLog("openTabByName: already in flight for", tabKey);
            return await this._openTabPromises.get(tabKey);
        }

        const openTabPromise = (async () => {
            if (options && !options.referrer) {
                const currentTabId = this.getSelectedTabId();
                if (currentTabId && currentTabId !== tab) {
                    options.referrer = currentTabId;
                }
            }

            let got_tab = null;
            let got_class = null;
            let already_here = null;

            switch (tab) {
                default:
                    console.error("no tab with name: ", tab);
                    break;
                case "settings":
                    got_class = SettingsPage;
                    break;
                case "conversations":
                    got_class = ConversationsPage;
                    break;
                case "messenger":
                    got_class = MessengerPage;
                    break;
                case "friends":
                    got_class = FriendsPage;
                    break;
                case "contact":
                    got_class = ContactPage;
                    break;
                case "materials":
                    got_class = MaterialsPage;
                    break;
                case "search":
                    got_class = SearchPage;
                    break;
                case "chat_preview_topic":
                    got_class = ChatTopicPreviewPage;
                    break;
                case "important":
                    got_class = ImportantPage;
                    break;
                case "chat_invite":
                    got_class = ChatInvitePreviewPage;
                    break;
            }

            if (check_existing == true && got_class) {
                this.tabs.forEach(item => {
                    if (item.getPageId() == got_class.getPageId()) {
                        already_here = item;
                    }
                })
            }

            if (already_here != null) {
                already_here.options = Object.assign({}, already_here.options, options);
                if (already_here.render_class) {
                    already_here.render_class.options = Object.assign({}, already_here.render_class.options, options);
                }
                if (!this.root || !this.root.isConnected) {
                    this.root = document.querySelector("#im_container");
                }
                if (this.root && already_here.render_class) {
                    const currentInDom = this.root.querySelector(`#im_page_containers .im_page[data-id="${already_here.getId()}"]`);
                    if (!currentInDom || !already_here.render_class.container || !already_here.render_class.container.isConnected) {
                        already_here.render_class.changeContainer(this.root);
                        await already_here.render();
                    }
                }
                if (options && already_here.render_class && typeof already_here.render_class.onSearch === 'function') {
                    already_here.render_class.onSearch(options.q ?? "", options.date ?? null);
                }
                await this.selectTab(this.tabs.indexOf(already_here));

                try {
                    if (this.root && already_here.render_class) {
                        already_here.render_class.removeLoadSkeleton(this.root);
                    }
                    document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
                } catch (e) {
                    console.error(e);
                }

                return already_here;
            } else {
                try {
                    if (!this.root || !this.root.isConnected) {
                        this.root = document.querySelector("#im_container");
                    }
                    got_tab = got_class.openTab(this.root, options);
                    if (got_tab != null) {
                        const skeletonTarget = got_tab.render_class.container || this.root;
                        if (skeletonTarget) got_tab.render_class.addLoadSkeleton(skeletonTarget);
                        imLog("Opened tab class:", got_tab.render_class);
                        await this.selectTab(this.addTab(got_tab));
                        try {
                            await got_tab.render();
                        } finally {
                            if (skeletonTarget) got_tab.render_class.removeLoadSkeleton(skeletonTarget);
                            document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
                        }
                    }
                } catch (e) {
                    console.error(e);
                    try {
                        document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
                    } catch (err) { }
                }

                return got_tab;
            }
        })();

        this._openTabPromises.set(tabKey, openTabPromise);
        try {
            return await openTabPromise;
        } finally {
            this._openTabPromises.delete(tabKey);
        }
    }

    addTab(tab) {
        this.tabs.push(tab);

        return this.tabs.indexOf(tab);
    }
    getVisibleTabs() {
        const vals = this.tabs.filter(t => t.visible() && t.getPageId() != "conversations");
        return [this.getTab("conversations"), ...vals];
    }
    getSelectedTab(tab) {
        if (this.selectedTabId === null || this.selectedTabId === undefined) return null;
        return this.tabs[this.selectedTabId] || null;
    }
    getSelectedTabId() {
        try {
            const tab = this.getSelectedTab();
            return tab ? (typeof tab.getPageId === 'function' ? tab.getPageId() : tab.id) : null;
        } catch (e) {
            return null;
        }
    }
    getTabs() { return this.tabs.map(t => t.id); }
    getTab(id) { return this.tabs.find(t => t.getPageId() == id); }

    clearDialogsCache() {
        imLog("IM | Clearing dialogs and chats cache for operator:", this.state?.group_id);

        if (this.lp && typeof this.lp.stop === 'function') {
            try {
                this.lp.stop();
            } catch (e) {
                console.error("Failed to stop LP:", e);
            }
        }

        if (this.conversations && typeof this.conversations.reset === 'function') {
            this.conversations.reset();
        }

        if (this.cached_profiles && typeof this.cached_profiles.clear === 'function') {
            this.cached_profiles.clear();
        }

        if (this.messenger && typeof this.messenger.reset === 'function') {
            this.messenger.reset();
        }

        this.clearTabsForSwitch();

        this.isReady = false;
        this.is_initing = false;
    }

    clearTabsForSwitch() {
        if (!Array.isArray(this.tabs)) return;
        const toClose = this.tabs.filter(t => {
            const pageId = typeof t.getPageId === 'function' ? t.getPageId() : t.id;
            if (pageId === "conversations") return false;
            if (this.state?.is_compact_mode_enabled && pageId === "messenger") return false;
            return true;
        });

        toClose.forEach(t => {
            try {
                if (t.render_class && typeof t.render_class.reset === 'function') {
                    t.render_class.reset();
                }
                if (t.render_class?.container) {
                    t.render_class.container.remove();
                }
            } catch (e) {}
        });

        this.tabs = this.tabs.filter(t => !toClose.includes(t));

        const messengerTab = this.tabs.find(t => (typeof t.getPageId === 'function' ? t.getPageId() : t.id) === "messenger");
        if (messengerTab && messengerTab.render_class && typeof messengerTab.render_class.reset === 'function') {
            messengerTab.render_class.reset();
        }

        this.selectedTabId = 0;
        this.updateTabs();
    }
}

class IMVariants {
    constructor() {
        this.items = [];
        this.currentIndex = 0;
    }

    setByIndex(id) {
        this.currentIndex = id;
        window.im = this.items[id];
    }

    set(im_obj) {
        const id = this.items.indexOf(im_obj);
        this.setByIndex(id);
    }

    getCurrent() { return this.items[this.currentIndex]; }
    getCurrentUser() { return this.items[0]; }
    getForX(id) {
        if (id > 0) {
            return this.getCurrentUser();
        } else {
            return this.getForGroup(id);
        }
    }

    getForGroup(group_id) {
        let found = null;
        this.items.forEach(item => {
            imLog("Check item state:", item.state, group_id);
            if (item.state.group_id == group_id) {
                imLog("Found variant for group:", item.state, group_id);
                found = item;
            }
        });

        if (found == null) {
            found = new InstantMessagesAndRelated(group_id);
            found.usage_type = "group";
            this.add(found);
        }

        return found;
    }

    getCompromise() {
        if (window.im.state.is_active) {
            return window.im;
        } else {
            return this.getCurrentUser();
        }
    }

    add(item) { return this.items.push(item); }
}

class IMState {
    constructor(im_link, group_id = null) {
        this.link = im_link;
        this.items = [];
        this.item_index = 0;
        this.group_id = group_id;
        this.isFastchat = false;

        this._mediaQuery = window.matchMedia('(max-width: 768px)');
        this._is_mobile = this._mediaQuery.matches;
        this._initMobileListener();

        this._is_hidden = typeof document !== 'undefined' ? document.hidden : false;
        this._is_focused = typeof document !== 'undefined' ? (typeof document.hasFocus === 'function' ? document.hasFocus() : true) : true;
        this._listeners = new Map();
        this._initVisibilityListener();

        this.pinned_groups_counters = {};

        if (this.group_id == null && window.openvk && window.openvk.current_id > 0) {
            this._initStorageSync();
            this._initPinnedGroupsStorageSync();
        }
    }

    _initPinnedGroupsStorageSync() {
        try {
            const cached = localStorage.getItem('im_pinned_groups_unread_counts');
            if (cached) {
                this.pinned_groups_counters = JSON.parse(cached) || {};
                this.renderPinnedGroupsCounters();
            }
        } catch (e) { }

        window.addEventListener('storage', (e) => {
            if (e.key === 'im_pinned_groups_unread_counts' && this.group_id == null) {
                try {
                    this.pinned_groups_counters = JSON.parse(e.newValue) || {};
                    this.renderPinnedGroupsCounters();
                } catch (err) { }
            }
        });

        window.addEventListener('focus', () => {
            if (this.group_id == null) {
                this.updatePinnedGroupsCounters();
            }
        });
    }

    _initStorageSync() {
        try {
            const cached = localStorage.getItem('im_unread_conversations_count');
            if (cached !== null) {
                const count = Number(cached);
                if (!isNaN(count)) {
                    this._updateCounter(count, false);
                }
            }
        } catch (e) { }

        window.addEventListener('storage', (e) => {
            if (e.key === 'im_unread_conversations_count' && this.group_id == null) {
                const val = Number(e.newValue);
                if (!isNaN(val) && val !== this.unread_counter) {
                    this._updateCounter(val, false);
                }
            }
        });
    }

    get is_mobile() {
        return this._is_mobile;
    }

    _initMobileListener() {
        const handler = (e) => {
            const wasMobile = this._is_mobile;
            this._is_mobile = e.matches;

            document.body.classList.toggle('im_mobile', this._is_mobile);

            if (wasMobile !== this._is_mobile) {
                imLog(`[IM] Viewport switched: is_mobile = ${this._is_mobile}`);

                const imContainer = document.getElementById("im_container");
                if (imContainer) {
                    if (this._is_mobile) {
                        imContainer.classList.remove("compact");
                        const pageLayout = document.getElementById("page_layout");
                        if (pageLayout && pageLayout.style.width === "968px") {
                            pageLayout.style.width = "";
                        }
                    } else if (localStorage.getItem("tw.im.modern_mode") === "1") {
                        imContainer.classList.add("compact");
                        const pageLayout = document.getElementById("page_layout");
                        if (pageLayout) {
                            pageLayout.style.width = "968px";
                        }
                    }
                }

                if (this.link.fastChats) {
                    if (this._is_mobile) {
                        this.link.fastChats.hide();
                    } else {
                        this.link.fastChats.render();
                    }
                }

                if (this.link.messenger) {
                    this.link.messenger.update();
                }
            }
        };

        if (typeof this._mediaQuery.addEventListener === 'function') {
            this._mediaQuery.addEventListener('change', handler);
        } else if (typeof this._mediaQuery.addListener === 'function') {
            this._mediaQuery.addListener(handler);
        }

        document.body.classList.toggle('im_mobile', this._is_mobile);
    }

    on(event, callback) {
        if (!this._listeners.has(event)) {
            this._listeners.set(event, new Set());
        }
        this._listeners.get(event).add(callback);
        return () => this.off(event, callback);
    }

    off(event, callback) {
        if (this._listeners.has(event)) {
            this._listeners.get(event).delete(callback);
        }
    }

    emit(event, ...args) {
        if (this._listeners.has(event)) {
            this._listeners.get(event).forEach(cb => {
                try {
                    cb(...args);
                } catch (e) {
                    console.error(`[IMState] Error in listener for event "${event}":`, e);
                }
            });
        }
    }

    get is_hidden() {
        return typeof document !== 'undefined' ? document.hidden : (this._is_hidden ?? false);
    }

    get is_focused() {
        return typeof document !== 'undefined' ? (typeof document.hasFocus === 'function' ? document.hasFocus() : (this._is_focused ?? true)) : (this._is_focused ?? true);
    }

    get is_visible() {
        return !this.is_hidden;
    }

    get is_tab_hidden() {
        return this.is_hidden || !this.is_focused;
    }

    get is_tab_visible() {
        return this.is_visible && this.is_focused;
    }

    _initVisibilityListener() {
        if (typeof document === 'undefined') return;

        const updateVisibilityAndFocus = () => {
            const wasHidden = this._is_hidden;
            const wasFocused = this._is_focused;
            this._is_hidden = document.hidden;
            this._is_focused = typeof document.hasFocus === 'function' ? document.hasFocus() : true;

            const isCurrentlyActive = !this._is_hidden && this._is_focused;
            const wasPreviouslyActive = !wasHidden && wasFocused;

            imLog(`[IM] Visibility/focus changed: is_hidden = ${this._is_hidden}, is_focused = ${this._is_focused}, active = ${isCurrentlyActive}`);

            this.emit('visibility_change', {
                is_hidden: !isCurrentlyActive,
                is_visible: isCurrentlyActive,
                was_hidden: !wasPreviouslyActive,
            });

            try {
                window.dispatchEvent(new CustomEvent('im:visibility_change', {
                    detail: {
                        is_hidden: !isCurrentlyActive,
                        is_visible: isCurrentlyActive,
                        was_hidden: !wasPreviouslyActive,
                    }
                }));
            } catch (e) { }

            if (isCurrentlyActive && !wasPreviouslyActive) {
                this._onTabBecameVisible();
            }
        };

        document.addEventListener('visibilitychange', updateVisibilityAndFocus);
        if (typeof window !== 'undefined') {
            window.addEventListener('focus', updateVisibilityAndFocus);
            window.addEventListener('blur', updateVisibilityAndFocus);
        }
    }

    _onTabBecameVisible() {
        if (this.link.fastChats && Array.isArray(this.link.fastChats.openedChats)) {
            this.link.fastChats.openedChats.forEach(c => {
                if (!c.isMinimized) {
                    if (c._readThrottleTimer) {
                        clearTimeout(c._readThrottleTimer);
                        c._readThrottleTimer = null;
                    }
                    c.lastReadMarkedId = 0;
                    this.link.fastChats.markChatAsRead(c.peerId);
                }
            });
        }

        if (this.link.messenger?.view) {
            const view = this.link.messenger.view;
            const currentConvo = typeof view.getCurrentChat === 'function' ? view.getCurrentChat() : null;
            if (currentConvo) {
                if (typeof view.onTabFocusOrVisible === 'function') {
                    view.onTabFocusOrVisible();
                } else {
                    if (view._wasAtEndBeforeBackground || (typeof view.isAtEnd === 'function' && view.isAtEnd(150))) {
                        view._scrollToEnd(false);
                        view._wasAtEndBeforeBackground = false;
                    }
                    if (typeof view._setupReadObserver === 'function') {
                        view._setupReadObserver();
                    }
                    if (typeof view._checkVisibleUnreadImmediate === 'function') {
                        view._checkVisibleUnreadImmediate();
                    }
                }
            }
        }
    }

    getId() {
        try {
            return this.getOperator().id;
        } catch (e) {
            return window.openvk.current_id;
        }
    }
    get is_compact_mode_enabled() {
        if (this.is_mobile) {
            return false;
        }
        return localStorage.getItem("tw.im.modern_mode") === "1";
    }
    get is_debug() { return localStorage.getItem("tw.im.debug") === "1"; }
    get is_opened() { return location.pathname == "/im"; }
    get is_active() {
        try {
            if (!this.is_opened || !window.im) return false;
            if (this.is_compact_mode_enabled) {
                return true;
            }
            return window.im.getSelectedTabId() === "messenger";
        } catch (e) {
            return false;
        }
    }
    get is_group() { return this.group_id != null }

    getUnreadCounter() {
        return this.unread_counter || 0;
    }

    async fetchUnreadCounter() {
        try {
            if (!window.OVKAPI) return this.unread_counter || 0;
            const params = {};
            if (this.group_id != null) {
                params.group_id = Math.abs(this.group_id);
            }
            const res = await window.OVKAPI.call('messages.getUnreadConversations', params);
            const count = (res && typeof res.count === 'number') ? res.count : (typeof res === 'number' ? res : 0);
            this._updateCounter(count);
            return count;
        } catch (e) {
            console.error("Error fetching unread counter from API:", e);
            return this.unread_counter || 0;
        }
    }

    _updateCounter(new_number, syncStorage = true) {
        this.unread_counter = Number(new_number) || 0;

        if (this.group_id == null) {
            const bElements = document.querySelectorAll(".imc.counter b");
            bElements.forEach(el => {
                el.innerHTML = String(this.unread_counter);
            });

            const cntElements = document.querySelectorAll(".imc.counter");
            cntElements.forEach(el => {
                if (this.unread_counter < 1) {
                    el.classList.remove("shown");
                    el.classList.add("zero_counter");
                } else {
                    el.classList.add("shown");
                    el.classList.remove("zero_counter");
                }
            });

            updateFaviconBadge(this.unread_counter);

            if (syncStorage) {
                try {
                    localStorage.setItem('im_unread_conversations_count', String(this.unread_counter));
                } catch (e) { }
            }
        }
    }

    renderPinnedGroupsCounters() {
        const pinnedLinks = document.querySelectorAll("#_groupListPinnedGroups a.pinned_club");
        if (pinnedLinks.length === 0) return;

        pinnedLinks.forEach(link => {
            const href = link.getAttribute("href") || "";
            const m = href.match(/\/(?:club|public|event)(\d+)/);
            if (!m) return;
            const gid = m[1];
            const count = Number(this.pinned_groups_counters?.[gid] || 0);

            let obj = link.querySelector(".im_group_counter");
            if (count > 0) {
                if (!obj) {
                    obj = document.createElement("object");
                    obj.type = "internal/link";
                    obj.className = "imc counter shown im_group_counter";
                    obj.style.whiteSpace = "normal";
                    obj.innerHTML = `<a href="/im?as=-${gid}"><b>${count}</b></a>`;
                    obj.addEventListener("click", (e) => {
                        e.stopPropagation();
                        if (window.router && !window.router.isAjaxDisabled()) {
                            e.preventDefault();
                            window.router.route({ url: `/im?as=-${gid}` });
                        }
                    });
                    link.appendChild(obj);
                } else {
                    const b = obj.querySelector("b");
                    if (b) {
                        b.textContent = String(count);
                    } else {
                        obj.innerHTML = `<a href="/im?as=-${gid}"><b>${count}</b></a>`;
                    }
                    obj.className = "imc counter shown im_group_counter";
                }
            } else if (obj) {
                obj.remove();
            }
        });
    }

    setPinnedGroupsCounters(counts) {
        if (!counts || typeof counts !== 'object') return;
        this.pinned_groups_counters = { ...(this.pinned_groups_counters || {}), ...counts };
        try {
            localStorage.setItem('im_pinned_groups_unread_counts', JSON.stringify(this.pinned_groups_counters));
        } catch (e) { }
        this.renderPinnedGroupsCounters();
        if (window.im?.conversations && typeof window.im.conversations.update === "function") {
            window.im.conversations.update();
        }
    }

    setPinnedGroupCounter(groupId, count) {
        if (!groupId) return;
        this.pinned_groups_counters = this.pinned_groups_counters || {};
        this.pinned_groups_counters[String(groupId)] = Number(count) || 0;
        try {
            localStorage.setItem('im_pinned_groups_unread_counts', JSON.stringify(this.pinned_groups_counters));
        } catch (e) { }
        this.renderPinnedGroupsCounters();
        if (window.im?.conversations && typeof window.im.conversations.update === "function") {
            window.im.conversations.update();
        }
    }

    getPinnedGroupsCounters() {
        return this.pinned_groups_counters || {};
    }

    getOtherUnreadGroupsCount() {
        const userState = window.im_variants?.getCurrentUser()?.state || this;
        const counts = userState.pinned_groups_counters || this.pinned_groups_counters || {};
        const activeGid = this.group_id != null ? String(Math.abs(this.group_id)) : null;

        let count = 0;
        for (const [gid, unread] of Object.entries(counts)) {
            if (activeGid && String(gid) === activeGid) continue;
            if (Number(unread) > 0) {
                count++;
            }
        }
        return count;
    }

    async loadEditableGroupIds() {
        if (this._editable_group_ids && this._editable_group_ids.length > 0) {
            return this._editable_group_ids;
        }

        try {
            const cached = localStorage.getItem('im_editable_group_ids');
            if (cached) {
                this._editable_group_ids = JSON.parse(cached);
            }
        } catch (e) { }

        try {
            const res = await window.OVKAPI.call('messages.getEditableGroups', { count: 100 });
            if (res && res.items) {
                this._editable_group_ids = res.items.map(g => String(g.id));
                try {
                    localStorage.setItem('im_editable_group_ids', JSON.stringify(this._editable_group_ids));
                } catch (e) { }
            }
        } catch (e) {
            console.error("IM | Failed to load editable groups:", e);
        }

        return this._editable_group_ids || [];
    }

    async updatePinnedGroupsCounters() {
        if (!window.OVKAPI) return;

        const groupIdsSet = new Set();

        const pinnedLinks = document.querySelectorAll("#_groupListPinnedGroups a.pinned_club");
        pinnedLinks.forEach(link => {
            const href = link.getAttribute("href") || "";
            const m = href.match(/\/(?:club|public|event)(\d+)/);
            if (m) {
                groupIdsSet.add(m[1]);
            }
        });

        try {
            const editableIds = await this.loadEditableGroupIds();
            editableIds.forEach(id => groupIdsSet.add(String(id)));
        } catch (e) { }

        if (groupIdsSet.size === 0) return;

        const groupIds = Array.from(groupIdsSet);

        try {
            const res = await window.OVKAPI.call('messages.getUnreadConversations', {
                group_ids: groupIds.join(",")
            });

            if (res && res.counts) {
                this.setPinnedGroupsCounters(res.counts);
            }
        } catch (e) {
            console.error("IM | Failed to fetch pinned groups unread counters:", e);
        }
    }

    async _loadCurrent() {
        this.items = [];
        this.item_index = 0;
        if (this.group_id == null) {
            if (this.link.report_data) {
                this.items.push(await ChatGeneralForm.resolveByIdAndReturnClass(this.link.report_data.author_id));
            } else {
                let currentProfile = this.link.cached_profiles._findCachedProfileById(window.openvk.current_id);
                if (!currentProfile) {
                    try {
                        const raw = sessionStorage.getItem('ovk_user_profile_' + window.openvk.current_id);
                        if (raw) {
                            const parsed = JSON.parse(raw);
                            if (parsed && parsed.id == window.openvk.current_id) {
                                currentProfile = new ChatGeneralForm(parsed);
                            }
                        }
                    } catch (e) { }
                }

                if (!currentProfile) {
                    let _v = await window.OVKAPI.call('users.get', {
                        'user_ids': window.openvk.current_id,
                        'fields': ChatGeneralForm.BASE_FIELDS,
                    });
                    if (_v && _v[0]) {
                        currentProfile = new ChatGeneralForm(_v[0]);
                        try {
                            sessionStorage.setItem('ovk_user_profile_' + window.openvk.current_id, JSON.stringify(_v[0]));
                        } catch (e) { }
                    }
                }

                if (currentProfile) {
                    this.items.push(currentProfile);
                }
            }
        } else {
            let groupProfile = this.link.cached_profiles._findCachedProfileById(this.group_id);
            if (!groupProfile) {
                let _v = await window.OVKAPI.call('groups.getById', {
                    'group_ids': Math.abs(this.group_id),
                    'fields': ChatGeneralForm.BASE_FIELDS,
                });
                if (_v && _v[0]) {
                    groupProfile = new ChatGeneralForm(_v[0]);
                }
            }
            if (groupProfile) {
                this.items.push(groupProfile);
            }
        }

        this.link.cached_profiles._addProfileCache(this.getOperator());
        this.item_index = 0;
    }

    getOperator() {
        if (!this.items[this.item_index]) {
            return new ChatGeneralForm();
        }

        return this.items[this.item_index];
    }

    getCurrentConvo() {
        const v = this.link.messenger.getCurrentChat();
        if (!v) {
            return new ChatGeneralForm();
        }

        return v;
    }

    async _checkSel(loc, sel_id = null) {
        if (!this.is_opened) {
            return;
        }

        const _sel = sel_id == null ? Number(loc ? loc.searchParams.get('sel') : 0) : sel_id;
        const joinByTopic = loc ? loc.searchParams.get("joinByTopic") : null;
        const joinCode = loc ? (loc.searchParams.get("join") || loc.searchParams.get("invite")) : null;
        const as = loc ? loc.searchParams.get("as") : null;

        try {
            if (!this.link.getTab("conversations") || (!this.is_compact_mode_enabled && !_sel && !joinCode)) {
                await this.link.openTabByName("conversations");
            }
        } catch (e) {
            console.error(e);
        }

        if (joinCode) {
            this.link.openTabByName("chat_invite", true, {
                joinCode: joinCode,
                act:  loc && loc.searchParams.get("act") == "topic" ? ("topic") : "chat"
            });
            return;
        }

        if (_sel) {
            const peer = await this.link.conversations._resolveSel(_sel);
            if (peer) {
                const _l = this.link.messenger.getChatWith(peer);
                await this.link.messenger.selectConversation(_l);

                const hashMatch = (loc.hash || location.hash || "").match(/#?msg-?\d+-(\d+)/);
                const queryMsgId = loc.searchParams ? (loc.searchParams.get("msgid") || loc.searchParams.get("msg_id") || loc.searchParams.get("msg")) : null;
                const targetMsgId = hashMatch ? Number(hashMatch[1]) : (queryMsgId ? Number(queryMsgId) : null);
                if (targetMsgId) {
                    setTimeout(() => {
                        this.link.messenger.goToMessage({ id: targetMsgId, peer_id: _sel }, _l);
                    }, 50);
                }

                return _l;
            } else {
                console.error('No peer with this id!', sel_id);
            }
        } else if (!this.isFastchat && this.is_compact_mode_enabled) {
            try {
                if (this.link.messenger) {
                    this.link.messenger.currentChatId = null;
                }
                const messengerTab = await this.link.openTabByName("messenger");
                if (messengerTab && messengerTab.render_class) {
                    await messengerTab.render();
                }
            } catch (e) {
                console.error(e);
            }
        }

        const u = new URL(location.href);
        if (u.searchParams.get("as") != as) {
            this._pushState(loc.toString());
        }
    }

    async setChatByPeerId(sel_id) {
        await this._checkSel(new URL(location.href), sel_id);
    }

    _pushState(url) {
        if (this.isFastchat == true) {
            imLog.info("this.isFastchat: ", this.isFastchat, " url: ", url);
            return;
        }

        if (url === location.href) {
            return;
        }

        history.pushState({ 'from_messenger': 1 }, null, url);
    }

    async _resolveState() {
        const _url = new URL(location.href);
        if (!this.isFastchat) {
            await this._checkSel(_url);
        }
    }

    setSwitching(val) {
        this.is_switching = val;
    }

    _toggleScrollMode(enable = true) {
        u('body').removeClass('no-scroll');
    }

    _changeHeight(container) {
        if (this.isFastchat) {
            return;
        }

        if (!container || typeof container.querySelector !== 'function') {
            return;
        }

        const tabsEl = container.querySelector('#im_page_tabs');
        if (!tabsEl) {
            return;
        }

        let tabs_height = tabsEl.clientHeight;
        //container.style.minHeight = window.outerHeight - tabs_height - maybe_distance + 'px';
    }

    async _resolvePosition(url = null, from_msg = false, firstLoad = false) {
        this._resolvePositionVersion = (this._resolvePositionVersion || 0) + 1;
        const myVersion = this._resolvePositionVersion;
        imLog("_resolvePosition", myVersion);

        if (window.openvk.current_id == 0 || window.openvk.disable_ajax == 1) {
            return false;
        }

        const n_url = new URL(url || location.href, location.origin);
        let should_fullsize = n_url.pathname === "/im";
        if (from_msg) { should_fullsize = true; }

        if (this._resolvePositionVersion !== myVersion) {
            imLog("_resolvePosition: stale call aborted before start", myVersion);
            return false;
        }

        if (should_fullsize) {
            imLog("position is in page", myVersion);

            this.isFastchat = false;
            if (this.link.fastChats) {
                this.link.fastChats.hide();
            }

            const pageContent = document.querySelector('.page_content');
            if (pageContent) {
                const targetAs = n_url ? n_url.searchParams.get("as") : null;
                const currentGroupId = window.im?.state?.group_id != null ? String(window.im.state.group_id) : null;
                const asChanged = (targetAs || null) !== (currentGroupId || null);
                if (!pageContent.querySelector('#im_container') || asChanged) {
                    if (this._resolvePositionVersion !== myVersion) {
                        imLog("_resolvePosition: stale before insertIn", myVersion);
                        return false;
                    }
                    pageContent.innerHTML = "";
                    await window.im_class.insertIn(pageContent, targetAs, false, true, null, true, asChanged);
                } else {
                    const self = window.im || window.im_variants.getCurrentUser();
                    self.rewriteTabs(pageContent);
                    if (!this.isFastchat && this.is_compact_mode_enabled) {
                        const imContainer = document.querySelector("#im_container");
                        if (imContainer) {
                            imContainer.classList.add("compact");
                        }
                        u("#page_layout").attr("style", "width: 968px;");
                    }
                }
            }

            if (this._resolvePositionVersion !== myVersion) {
                imLog("_resolvePosition: stale after insertIn", myVersion);
                return false;
            }

            if (!from_msg && location.pathname !== "/im") {
                imLog("_resolvePosition: URL changed away from /im, aborting", location.pathname);
                return false;
            }

            u('body').addClass("no_footer");

            await this._resolveState();

            if (this._resolvePositionVersion !== myVersion) {
                imLog("_resolvePosition: stale after _resolveState", myVersion);
                return false;
            }

            try {
                this.removeLoadSkeleton(pageContent);
                document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
            } catch (e) { }

            return true;
        } else {
            imLog("position is in fastchats", myVersion);
            if (!this.link.fastChats.isInserted) {
                if (this._resolvePositionVersion !== myVersion) {
                    imLog("_resolvePosition: stale before insertSelf", myVersion);
                    return false;
                }
                await this.link.fastChats.insertSelf();
            } else {
                this.link.fastChats.show();
                this.isFastchat = true;
            }
        }
        return false;
    }

    addLoadSkeleton(container) {
        if (!container) return;
        container.insertAdjacentHTML("afterbegin", `<div id="load_skeleton" class="im_page_loader"><img src="/assets/packages/static/openvk/img/loading_mini.gif" alt="..." /></div>`);
    }

    removeLoadSkeleton(container) {
        try {
            if (container && container.querySelector && container.querySelector("#load_skeleton")) {
                container.querySelectorAll("#load_skeleton").forEach(el => el.remove());
            }
        } catch (e) { }
        try {
            document.querySelectorAll("#load_skeleton").forEach(el => el.remove());
        } catch (e) { }
    }

    isCommon() {
        return window.im_variants.items.indexOf(this.link) == window.im_variants.currentIndex;
    }

    isCurrentUser() {
        return this.link.usage_type == "current_user";
    }

    reload() {
        location.reload();
    }
}

class SettingsPage extends IMPage {
    static getPageId() { return "settings"; }

    render(container) {
        this.getNode().addClass("page-other");

        const show_mail = true; //location.hostname == "openvk.org";
        container.insertAdjacentHTML("beforeend", `
            <div class="messenger-settings">
                <div>
                    <div class="messenger-settings-title">
                        <b>OpenVK Polylogues</b>
                    </div>
                    <div>
                        <label><input onchange="window.im.state.reload()" id="im.modern_mode" type="checkbox">${tr("im_option_compact_mode")} (beta)</label>
                        <label><input id="viewers.photo.list" type="checkbox">${tr("im_option_photo_viewer")} (Beta)</label>
                        <label><input id="emoji.skin_tones" type="checkbox">${tr("im_option_skin_tones")}</label>
                    </div>
                    <div>
                        <label><input id="im.mute_all" type="checkbox">${tr("im_option_mute_local")}</label>
                    </div>
                    <div>
                        <label><input id="im.debug" type="checkbox">${tr("im_option_debug")}</label>
                        <label><input id="im.disable_lottie" type="checkbox">${tr("im_option_disable_animated_stickers")}</label>
                        <p style="margin-top: 10px;">
                            <input type="button" class="button" id="im_read_all_btn" value="${tr("im_option_read_all")}" />
                        </p>
                        ${show_mail ? `<p><a onclick="window.im.messenger.selectConversationByPeerId(window.openvk.dev_id)">${tr("report_bug")}</a></p>` : ""}
                    </div>
                </div>
            </div>
        `);
        container.querySelectorAll("input[type=checkbox]").forEach((item) => {
            if (item.id === "im.24h") {
                const val = localStorage.getItem("tw." + item.id);
                item.checked = val !== null ? val === "1" : true;
            } else {
                item.checked = localStorage.getItem("tw." + item.id) == "1" || false;
            }
            item.addEventListener("change", (e) => {
                localStorage.setItem("tw." + e.target.id, Number(e.target.checked));
            });
        });

        const readAllBtn = container.querySelector("#im_read_all_btn");
        if (readAllBtn) {
            readAllBtn.addEventListener("click", async (e) => {
                const btn = e.target;
                btn.disabled = true;
                try {
                    await window.OVKAPI.call("messages.markAsRead", {
                        mark_conversation_as_read: 1
                    });
                    const convs = window.im?.conversations?.all_convs || [];
                    for (const conv of convs) {
                        conv.unread_count = 0;
                        if (conv.last_message_id) {
                            conv.in_read = conv.last_message_id;
                        }
                        if (conv.peer) {
                            conv.peer.unread_count = 0;
                            if (conv.last_message_id) {
                                conv.peer.in_read = conv.last_message_id;
                            }
                            if (conv.peer._chunks && typeof conv.peer._chunks.getMessages === "function") {
                                conv.peer._chunks.getMessages().forEach(m => {
                                    if (m.data) m.data.read_state = 1;
                                    m.read_state = 1;
                                });
                                if (typeof conv.peer._chunks._invalidateCache === "function") {
                                    conv.peer._chunks._invalidateCache();
                                }
                            }
                        }
                    }
                    if (window.im?.fastChats && Array.isArray(window.im.fastChats.openedChats)) {
                        window.im.fastChats.openedChats.forEach(c => {
                            c.unreadCount = 0;
                        });
                        if (typeof window.im.fastChats.render === "function") {
                            window.im.fastChats.render();
                        }
                    }
                    if (window.im?.state && typeof window.im.state._updateCounter === "function") {
                        window.im.state._updateCounter(0);
                    }
                    if (window.im?.conversations && typeof window.im.conversations.update === "function") {
                        window.im.conversations.update();
                    }
                    if (typeof makeError === "function") {
                        makeError(tr("im_all_messages_marked_as_read"), "Green", 4000);
                    }
                } catch (err) {
                    console.error("Failed to mark all as read:", err);
                    if (typeof fastError === "function") {
                        fastError(String(err?.message || err?.error_msg || err));
                    }
                } finally {
                    btn.disabled = false;
                }
            });
        }
    }
}

class YellowHeader {
    setPageTitle(title) {
        console.log("IM | Upd title to ", title);
        window.setBaseTitle(String(title))
    }

    changeYellowHeader(text, append_switch_button = true) {
        if (window.im.state.isFastchat == true) {
            u("body #fastchats_chat #fastchat_head b").html(text);
            return;
        }

        u(".page_yellowheader").html(text);
    }

    changeByConvNumber(conv_number) {
        if (conv_number > 7) {
            return this.changeYellowHeader(tr("conversations_count_title", conv_number));
        }

        return this.changeYellowHeader(tr("messages"));
    }

    changeYellowHeaderByPeer(peer) {
        if (window.im.state.is_group) {
            this.changeYellowHeader(tr("group_messages"));
            return;
        }

        switch (peer.supposed_type) {
            case "chat":
                this.changeYellowHeader(tr("conversation_title_chat"));
                break;
            case "user":
                if (peer.id === window.openvk.current_id) {
                    this.changeYellowHeader(tr("saved_messages"));
                    break;
                }

                this.changeYellowHeader(tr("conversation_title_user", escapeHtml(ovk_proc_strtr(peer.getName(), 50))));
                break;
            case "club":
                this.changeYellowHeader(tr("conversation_title_club"));
                break;
        }
    }
}

class ProfilesCache {
    constructor() {
        this.cached_profiles = [];
        this._pending_fetches = new Set();
    }

    clear() {
        if (Array.isArray(this.cached_profiles)) {
            this.cached_profiles.forEach(p => {
                if (p && typeof p.reset === 'function') {
                    p.reset();
                } else if (p && p._chunks && typeof p._chunks.reset === 'function') {
                    p._chunks.reset();
                }
            });
        }
        this.cached_profiles = [];
        this._pending_fetches.clear();
    }

    _addProfileCache(profile, remove_current = true) {
        if (!profile) return;
        const similar = this._findCachedProfileById(profile.id);
        if (similar) {
            if (remove_current == false) {
                return;
            }

            this.cached_profiles[this.cached_profiles.indexOf(similar)] = profile;
        } else {
            this.cached_profiles.push(profile);
        }
    }

    _moveToProfileCache(profiles = [], groups = [], chats = [], remove_current = true) {
        if (typeof chats === 'boolean') {
            remove_current = chats;
            chats = [];
        }
        (profiles || []).forEach((profile) => {
            if (profile && typeof profile === 'object' && profile.id != null) {
                this._addProfileCache(new ChatGeneralForm(profile), remove_current);
            }
        });
        (groups || []).forEach((group) => {
            if (group && typeof group === 'object' && group.id != null) {
                this._addProfileCache(new ChatGeneralForm(group), remove_current);
            }
        });
        (chats || []).forEach((chat) => {
            if (chat && typeof chat === 'object' && chat.id != null) {
                const chatId = Number(chat.id);
                const fullId = chatId < 2000000000 ? chatId + 2000000000 : chatId;
                this._addProfileCache(new ChatGeneralForm(Object.assign({ id: fullId, type: 'chat' }, chat)), remove_current);
            }
        });
    }

    _findCachedProfileById(id) {
        if (id == null) return null;
        const numId = Number(id);
        const similar = this.cached_profiles.filter((item) => {
            if (item.id == id || item.id == numId) return true;
            if (numId >= 2000000000 && item.supposed_type === 'chat' && item.id == (numId - 2000000000)) return true;
            if (numId < 2000000000 && numId > 0 && item.supposed_type === 'chat' && (Number(item.id) + 2000000000) == numId) return true;
            return false;
        });
        if (similar.length == 0) return null;
        return similar[0];
    }

    _findProfile(id) {
        return this._findCachedProfileByIdEvenIfNotCached(id);
    }

    _findCachedProfileByIdEvenIfNotCached(id) {
        if (id == null) return null;
        const found = this._findCachedProfileById(id);
        if (found) return found;

        const numId = Number(id);
        if (numId && !this._pending_fetches.has(numId)) {
            this._pending_fetches.add(numId);

            if (numId >= 2000000000) {
                const chatId = numId - 2000000000;
                window.OVKAPI.call('messages.getChat', { chat_id: chatId, fields: 'photo_50,photo_100' }).then(res => {
                    if (res && typeof res === 'object') {
                        const chatForm = new ChatGeneralForm(Object.assign({ id: numId, type: 'chat' }, res));
                        this._addProfileCache(chatForm);
                        if (window.im?.messenger) {
                            window.im.messenger.update();
                        }
                    }
                }).catch(e => {
                    console.error("Failed to fetch chat for ID " + numId, e);
                }).finally(() => {
                    this._pending_fetches.delete(numId);
                });
            } else if (numId < 0) {
                window.OVKAPI.call('groups.getById', { group_ids: Math.abs(numId), fields: 'photo_50,photo_100,online' }).then(res => {
                    if (Array.isArray(res) && res.length > 0) {
                        this._addProfileCache(new ChatGeneralForm(res[0]));
                        if (window.im?.messenger) {
                            window.im.messenger.update();
                        }
                    }
                }).catch(e => {
                    console.error("Failed to fetch group for ID " + numId, e);
                }).finally(() => {
                    this._pending_fetches.delete(numId);
                });
            } else {
                window.OVKAPI.call('users.get', { user_ids: numId, fields: 'photo_50,photo_100,online,sex' }).then(res => {
                    if (Array.isArray(res) && res.length > 0) {
                        this._addProfileCache(new ChatGeneralForm(res[0]));
                        if (window.im?.messenger) {
                            window.im.messenger.update();
                        }
                    }
                }).catch(e => {
                    console.error("Failed to fetch user for ID " + numId, e);
                }).finally(() => {
                    this._pending_fetches.delete(numId);
                });
            }
        }

        return null;
    }
}

export class LongPollConnection {
    constructor(im) {
        this.stopped = false;
        this.link = im;
        this.xhr = null;
        this.retryDelay = 1000;
        this.retryTimer = null;
    }

    async create(group_id = null) {
        const params = {};
        if (group_id) {
            params.group_id = group_id;
        }
        try {
            this.lp = await window.OVKAPI.call('messages.getLongPollServer', params);
            imLog("LP | Created connection to the current user");
            this.retryDelay = 1000;
            return true;
        } catch (e) {
            console.error("LP | Failed to getLongPollServer:", e);
            return false;
        }
    }

    stop() {
        this.stopped = true;
        if (this.retryTimer) {
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        }
        if (this.xhr) {
            try { this.xhr.abort(); } catch (e) { }
            this.xhr = null;
        }
    }

    get is_stopped() {
        return this.stopped === true || (!this.link.state.isCommon() && !this.link.state.isCurrentUser());
    }

    getFirstCounter() {
        return this.lp ? (this.lp.unread_count ?? 0) : 0;
    }

    listen() {
        if (this.is_stopped) {
            imLog("LP | stop is set, not listening.");
            return;
        }

        if (!this.lp || !this.lp.server) {
            this.scheduleRetry(2000, async () => {
                const ok = await this.create(Math.abs(this.link.state.group_id));
                if (ok) {
                    this.link.state._updateCounter(this.getFirstCounter());
                    this.listen();
                }
            });
            return;
        }

        if (this.xhr) {
            try { this.xhr.abort(); } catch (e) { }
            this.xhr = null;
        }

        this.xhr = new XMLHttpRequest();
        const mode = 2 + 8 + 32 + 64 + 128 + 256; // 256 - custom fields

        let serverUrl = this.lp.server;
        if (!/^https?:\/\//i.test(serverUrl)) {
            serverUrl = window.location.protocol + '//' + serverUrl;
        }

        const connection_string = serverUrl + '?key=' + this.lp.key + '&ts=' + this.lp.ts + '&pts=' + this.lp.pts + '&mode=' + mode + '&version=' + 3;

        this.xhr.open('GET', connection_string, true);
        this.xhr.timeout = 35000;

        this.xhr.onload = async () => {
            if (this.xhr.status !== 200) {
                this.handleError(`HTTP ${this.xhr.status}`);
                return;
            }

            let data = null;
            try {
                data = JSON.parse(this.xhr.responseText);
            } catch (e) {
                this.handleError("Non-JSON response (Cloudflare/Gateway page)");
                return;
            }

            this.retryDelay = 1000;

            if (data.failed) {
                if (data.failed === 1) {
                    this.lp.ts = data.ts;
                    this.scheduleNext(50);
                } else if (data.failed === 2 || data.failed === 3) {
                    this.scheduleRetry(1000, async () => {
                        const ok = await this.create(Math.abs(this.link.state.group_id));
                        if (ok) {
                            this.link.state._updateCounter(this.getFirstCounter());
                            this.listen();
                        }
                    });
                } else {
                    this.handleError(`LP failed code: ${data.failed}`);
                }
                return;
            }

            if (data.updates && data.updates.length > 0) {
                for (const event of data.updates) {
                    await this.link.event_handler.handle(event);
                }
            }
            if (data.ts) {
                this.lp.ts = data.ts;
            }

            this.scheduleNext(50);
        };

        this.xhr.onerror = () => this.handleError("Network disconnected");

        this.xhr.ontimeout = () => {
            if (!this.is_stopped) {
                this.listen();
            }
        };

        this.xhr.send();
    }

    handleError(reason) {
        if (this.is_stopped) return;
        console.warn(`[IM] LP Error: ${reason}. Backoff delay: ${this.retryDelay / 1000}s`);

        const delay = this.retryDelay;
        this.retryDelay = Math.min(15000, this.retryDelay * 2);

        this.scheduleRetry(delay, () => this.listen());
    }

    scheduleNext(delay = 50) {
        if (this.is_stopped) return;
        if (this.retryTimer) clearTimeout(this.retryTimer);
        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.listen();
        }, delay);
    }

    scheduleRetry(delay, callback) {
        if (this.is_stopped) return;
        if (this.retryTimer) clearTimeout(this.retryTimer);
        this.retryTimer = setTimeout(async () => {
            this.retryTimer = null;
            if (!this.is_stopped) {
                await callback();
            }
        }, delay);
    }
}

export class FastChats {
    static PINNED_LIMIT = 50;

    constructor() {
        this.isInserted = false;
        this._hasLoadedData = false;
        this.topZIndex = 10000;
        this.onlineWindow = {
            isOpened: false,
            friends: [],
            allFriends: [],
            showAll: false,
            searchQuery: "",
            position: null,
            zIndex: 10000,
            isFocused: false
        };
        this.openedChats = [];
        this.currentUserId = window.openvk ? window.openvk.current_id : 0;
        this.currentUserAvatar = "";
    }

    getPinnedPeersIds() {
        return this.openedChats.map(c => c.peerId);
    }

    pinPeer(convo) {
        const uid = typeof convo === "number" ? convo : convo.id;
        this.openChat(uid, false, true);
    }

    unpinPeer(convo) {
        const uid = typeof convo === "number" ? convo : convo.id;
        this.closeChat(uid);
    }

    shouldBeShown() {
        if (window.im?.state?.is_mobile) return false;
        const isImPage = location.pathname === "/im" || (window.im && window.im.state && window.im.state.is_opened);
        return isImWarningRemoved() && !isImPage && this.currentUserId > 0;
    }

    async insertSelf() {
        if (!isImWarningRemoved() || !this.shouldBeShown()) return;

        let container = document.querySelector("#fastchats_container");
        if (!container) {
            container = document.createElement("div");
            container.id = "fastchats_container";
            document.body.appendChild(container);
        }

        this.isInserted = true;
        if (!this._hasLoadedData) {
            this._hasLoadedData = true;
            await this.loadInitialData();
        }
        this.render();
    }

    async loadInitialData() {
        try {
            if (this.currentUserId > 0) {
                const operator = window.im?.state?.getOperator();
                if (operator && typeof operator.getAvatar === 'function' && operator.getAvatar()) {
                    this.currentUserAvatar = operator.getAvatar();
                } else {
                    const cachedUser = window.im?.cached_profiles?._findCachedProfileById(this.currentUserId);
                    if (cachedUser && typeof cachedUser.getAvatar === 'function' && cachedUser.getAvatar()) {
                        this.currentUserAvatar = cachedUser.getAvatar();
                    } else {
                        const userRes = await window.OVKAPI.call('users.get', {
                            user_ids: this.currentUserId,
                            fields: 'photo_50'
                        });
                        if (userRes && userRes[0]) {
                            this.currentUserAvatar = userRes[0].photo_50;
                        }
                    }
                }
            }

            await this.loadOnlineFriends();
            this.restoreSavedState();
        } catch (e) {
            console.error("FastChats | loadInitialData error:", e);
        }
    }

    async loadOnlineFriends() {
        try {
            const res = await window.OVKAPI.call('friends.get', {
                fields: 'first_name,last_name,photo_50,online,last_seen,sex',
                order: 'hints'
            });
            if (res && res.items) {
                const sorted = [...res.items].sort((a, b) => {
                    const aOn = (a.online === 1 || a.online === true) ? 1 : 0;
                    const bOn = (b.online === 1 || b.online === true) ? 1 : 0;
                    return bOn - aOn;
                });
                this.onlineWindow.allFriends = sorted;
                this.onlineWindow.friends = sorted.filter(f => f.online === 1 || f.online === true);
            }
        } catch (e) {
            console.error("FastChats | loadOnlineFriends error:", e);
        }
    }

    restoreSavedState() {
        try {
            const saved = localStorage.getItem("im.fastchats.state");
            if (saved) {
                const parsed = JSON.parse(saved);
                if (parsed.onlineWindowOpened !== undefined) {
                    this.onlineWindow.isOpened = parsed.onlineWindowOpened;
                }
                if (parsed.onlinePosition) {
                    this.onlineWindow.position = parsed.onlinePosition;
                }
                if (Array.isArray(parsed.chats)) {
                    parsed.chats.forEach(c => {
                        this.openChat(c.peerId, c.isMinimized, false, c.position, c.zIndex);
                    });
                }
            }
        } catch (e) {
            console.error("FastChats | restoreSavedState error:", e);
        }
    }

    saveState() {
        try {
            const state = {
                onlineWindowOpened: this.onlineWindow.isOpened,
                onlinePosition: this.onlineWindow.position,
                chats: this.openedChats.map(c => ({
                    peerId: c.peerId,
                    isMinimized: c.isMinimized,
                    position: c.position,
                    zIndex: c.zIndex
                }))
            };
            localStorage.setItem("im.fastchats.state", JSON.stringify(state));
        } catch (e) {
            console.error("FastChats | saveState error:", e);
        }
    }

    focusChat(peerId) {
        this.topZIndex++;
        const chat = this.openedChats.find(c => c.peerId === peerId);
        if (chat) {
            chat.zIndex = this.topZIndex;
            chat.isFocused = true;
        }
        this.openedChats.forEach(c => {
            if (c.peerId !== peerId) c.isFocused = false;
        });
        this.onlineWindow.isFocused = false;
        this.render();
        this.markChatAsRead(peerId);
    }

    moveChat(peerId, pos) {
        const chat = this.openedChats.find(c => c.peerId === peerId);
        if (chat) {
            if (chat.isMinimized) {
                chat.position = {
                    x: pos.x,
                    y: window.innerHeight - 350
                };
            } else {
                chat.position = pos;
            }
            this.saveState();
            this.render();
        }
    }

    focusOnline() {
        this.topZIndex++;
        this.onlineWindow.zIndex = this.topZIndex;
        this.onlineWindow.isFocused = true;
        this.openedChats.forEach(c => c.isFocused = false);
        this.render();
    }

    moveOnline(pos) {
        this.onlineWindow.position = pos;
        this.saveState();
        this.render();
    }

    getCantWriteText(chat) {
        const peerId = Number(chat.peerId);
        const reason = Number(chat.cantWriteReason || 0);

        if (peerId >= 2000000000) {
            if (reason === 915) return tr('cannot_write_chat_kicked');
            if (reason === 916) return tr('cannot_write_chat_left');
            return tr('cannot_write_chat_readonly');
        }
        if (peerId < 0) {
            if (reason === 18) return tr('cannot_write_user_deleted');
            return tr('cannot_write_group_disabled');
        }
        if (reason === 18) return tr('cannot_write_user_deactivated');
        if (reason === 900) return tr('cannot_write_blacklist');
        if (reason === 901) return tr('messages_blocked');
        return tr('cannot_write_default');
    }

    async openChat(peerId, isMinimized = false, save = true, position = null, zIndex = null) {
        this.topZIndex++;
        let chat = this.openedChats.find(c => c.peerId === peerId);
        if (chat) {
            chat.isMinimized = isMinimized;
            chat.zIndex = this.topZIndex;
            chat.isFocused = true;
            this.focusChat(peerId);
            if (save) this.saveState();
            if (!isMinimized) {
                if (chat.firstUnreadMsgId) {
                    setTimeout(() => this.scrollToUnread(peerId), 50);
                } else {
                    setTimeout(() => this.scrollToBottom(peerId), 50);
                }
            }
            return;
        }

        const friend = this.onlineWindow.allFriends.find(f => f.id === peerId) || this.onlineWindow.friends.find(f => f.id === peerId);
        const initialTitle = friend ? (friend.first_name + " " + friend.last_name) : "...";
        const initialPhoto = friend ? (friend.photo_50 || "") : "";

        if (!position) {
            const chatWidth = 250;
            const chatHeight = 350;
            const minTabWidth = 170;
            const gap = 5;
            let rightOffset = 20;
            const isOnlineWindowInRightCorner = this.onlineWindow.isOpened &&
                (!this.onlineWindow.position || this.onlineWindow.position.x > window.innerWidth - 300);

            if (isOnlineWindowInRightCorner) {
                const onlineWidth = 230;
                rightOffset += 15 + onlineWidth + gap;
            }

            this.openedChats.forEach(c => {
                if (c.peerId === peerId) return;
                rightOffset += (c.isMinimized ? minTabWidth : chatWidth) + gap;
            });

            const activeChatsCount = this.openedChats.filter(c => !c.isMinimized && c.peerId !== peerId).length;
            rightOffset += activeChatsCount * (chatWidth + gap);

            const spawnX = Math.max(10, window.innerWidth - rightOffset - chatWidth);
            const spawnY = Math.max(10, window.innerHeight - chatHeight);

            position = { x: spawnX, y: spawnY };
        }

        chat = {
            peerId,
            title: initialTitle,
            photo: initialPhoto,
            messages: [],
            isMinimized,
            isLoading: true,
            hasMore: false,
            text: "",
            unreadCount: 0,
            firstUnreadMsgId: null,
            position: position,
            zIndex: zIndex || this.topZIndex,
            isFocused: !isMinimized
        };
        if (!isMinimized) {
            this.openedChats.forEach(c => c.isFocused = false);
            this.onlineWindow.isFocused = false;
        }
        this.openedChats.push(chat);
        this.render();

        try {
            let title = initialTitle;
            let photo = initialPhoto;

            if (title === "..." || !photo) {
                const cached = window.im?.cached_profiles?._findCachedProfileById(peerId) || window.im?.conversations?._findConv(peerId)?.peer;
                if (cached) {
                    if (title === "..." && typeof cached.getTitle === 'function') title = cached.getTitle();
                    if (!photo && typeof cached.getAvatar === 'function') photo = cached.getAvatar();
                }

                if (title === "..." || !photo) {
                    if (peerId > 0 && peerId < 2000000000) {
                        const uRes = await window.OVKAPI.call('users.get', { user_ids: peerId, fields: 'photo_50' });
                        if (uRes && uRes[0]) {
                            title = uRes[0].first_name + " " + uRes[0].last_name;
                            photo = uRes[0].photo_50;
                            if (window.im && window.im.cached_profiles) {
                                window.im.cached_profiles._addProfileCache(new ChatGeneralForm(uRes[0]));
                            }
                        }
                    } else if (peerId < 0) {
                        const gRes = await window.OVKAPI.call('groups.getById', { group_ids: Math.abs(peerId), fields: 'photo_50' });
                        if (gRes && gRes[0]) {
                            title = gRes[0].name;
                            photo = gRes[0].photo_50;
                            if (window.im && window.im.cached_profiles) {
                                window.im.cached_profiles._addProfileCache(new ChatGeneralForm(gRes[0]));
                            }
                        }
                    } else if (peerId >= 2000000000) {
                        const cRes = await window.OVKAPI.call('messages.getChat', { chat_id: peerId - 2000000000, fields: 'photo_50' });
                        if (cRes) {
                            title = cRes.title;
                            photo = cRes.photo_50;
                        }
                    }
                }

                chat.title = title;
                chat.photo = photo;
            }

            try {
                const conv = window.im?.conversations?._findConv(peerId);
                const unreadCount = Number(conv?.unread_count || 0);
                const fetchCount = Math.min(100, Math.max(15, unreadCount + 5));
                const histRes = await window.OVKAPI.call('messages.getHistory', {
                    peer_id: peerId,
                    count: fetchCount,
                    extended: 1
                });

                if (histRes && Array.isArray(histRes.items)) {
                    chat.messages = histRes.items.reverse();
                    chat.hasMore = histRes.count > chat.messages.length;

                    const convObj = (histRes.conversations && histRes.conversations[0]) || conv;
                    chat.unreadCount = Number(convObj?.unread_count ?? (histRes.unread || 0));

                    const inReadCmid = Number(convObj?.in_read_cmid || 0);
                    const inReadId = Number(convObj?.in_read || 0);

                    let firstUnread = null;
                    if (chat.unreadCount > 0) {
                        for (const msg of chat.messages) {
                            const isOut = msg.from_id === this.currentUserId || msg.out === 1;
                            if (!isOut) {
                                const msgCmid = Number(msg.conversation_message_id || msg.local_id || 0);
                                const msgId = Number(msg.id || 0);
                                let isUnread = false;
                                if (inReadCmid > 0 && msgCmid > 0) {
                                    isUnread = msgCmid > inReadCmid;
                                } else if (inReadId > 0 && msgId > 0) {
                                    isUnread = msgId > inReadId;
                                } else {
                                    isUnread = (msg.read_state === 0 || msg.read_state === false || msg.unread === 1);
                                }
                                if (isUnread) {
                                    firstUnread = msg;
                                    break;
                                }
                            }
                        }
                    }
                    chat.firstUnreadMsgId = firstUnread ? firstUnread.id : null;
                } else {
                    chat.messages = [];
                    chat.hasMore = false;
                }
            } catch (histErr) {
                console.warn("FastChats | messages.getHistory failed (new dialog):", histErr);
                chat.messages = [];
                chat.hasMore = false;
            }

            try {
                const conv = window.im?.conversations?._findConv(peerId);
                const convObj = (histRes && histRes.conversations && histRes.conversations[0]) || conv?._conversation || conv;

                if (convObj && convObj.can_write !== undefined) {
                    if (typeof convObj.can_write === 'object' && convObj.can_write !== null) {
                        chat.canWrite = Boolean(convObj.can_write.allowed);
                        chat.cantWriteReason = convObj.can_write.reason || 0;
                    } else {
                        chat.canWrite = Boolean(convObj.can_write);
                        chat.cantWriteReason = 0;
                    }
                    if (!chat.canWrite) {
                        chat.cantWriteText = this.getCantWriteText(chat);
                    } else {
                        chat.cantWriteReason = null;
                        chat.cantWriteText = null;
                    }
                } else if (conv && typeof conv.canWrite === 'function') {
                    chat.canWrite = conv.canWrite();
                    if (!chat.canWrite && typeof conv.getCantWriteInfo === 'function') {
                        const info = conv.getCantWriteInfo();
                        chat.cantWriteReason = info.reason;
                        chat.cantWriteText = info.text;
                    }
                } else {
                    try {
                        const convById = await window.OVKAPI.call('messages.getConversationsById', { peer_ids: peerId });
                        if (convById && convById.items && convById.items[0]) {
                            const cItem = convById.items[0];
                            const fetchedConv = cItem.conversation || cItem;
                            if (fetchedConv && fetchedConv.can_write !== undefined) {
                                if (typeof fetchedConv.can_write === 'object' && fetchedConv.can_write !== null) {
                                    chat.canWrite = Boolean(fetchedConv.can_write.allowed);
                                    chat.cantWriteReason = fetchedConv.can_write.reason || 0;
                                } else {
                                    chat.canWrite = Boolean(fetchedConv.can_write);
                                    chat.cantWriteReason = 0;
                                }
                                if (!chat.canWrite) {
                                    chat.cantWriteText = this.getCantWriteText(chat);
                                } else {
                                    chat.cantWriteReason = null;
                                    chat.cantWriteText = null;
                                }
                            }
                        }
                    } catch (e) {
                        console.warn("FastChats | getConversationsById failed:", e);
                    }
                }

                if (chat.canWrite === undefined) {
                    const cachedPeer = window.im?.cached_profiles?._findCachedProfileById(peerId);
                    if (cachedPeer && typeof cachedPeer.can === 'function') {
                        chat.canWrite = cachedPeer.can('write');
                        if (!chat.canWrite && typeof cachedPeer.getCantWriteInfo === 'function') {
                            const info = cachedPeer.getCantWriteInfo();
                            chat.cantWriteReason = info.reason;
                            chat.cantWriteText = info.text;
                        }
                    } else {
                        chat.canWrite = true;
                    }
                }
            } catch (eCanWrite) {
                console.warn("FastChats | checking canWrite failed:", eCanWrite);
            }

            chat.isLoading = false;
            this.render();
            if (!isMinimized) {
                if (chat.firstUnreadMsgId) {
                    setTimeout(() => this.scrollToUnread(peerId), 50);
                } else {
                    setTimeout(() => this.scrollToBottom(peerId), 50);
                }
                setTimeout(() => this.markChatAsRead(peerId), 150);
            }
            if (save) this.saveState();
        } catch (e) {
            console.error("FastChats | openChat error:", e);
            chat.isLoading = false;
            this.render();
        }
    }

    closeChat(peerId) {
        this.openedChats = this.openedChats.filter(c => c.peerId !== peerId);
        this.saveState();
        this.render();
    }

    toggleChat(peerId) {
        const chat = this.openedChats.find(c => c.peerId === peerId);
        if (!chat) return;

        const chatWidth = 250;
        const minTabWidth = 170;
        const widthDiff = chatWidth - minTabWidth;
        const chatHeight = 350;

        chat.isMinimized = !chat.isMinimized;
        this.focusChat(peerId);

        if (!chat.isMinimized) {
            const curX = chat.position ? chat.position.x : (window.innerWidth - minTabWidth - 20);
            const newX = Math.max(10, curX - widthDiff);
            const newY = Math.max(10, window.innerHeight - chatHeight);

            chat.position = { x: newX, y: newY };

            if (chat.unreadCount > 0 && !chat.firstUnreadMsgId) {
                for (const msg of chat.messages) {
                    const isOut = msg.from_id === this.currentUserId || msg.out === 1;
                    if (!isOut && (msg.read_state === 0 || msg.read_state === false || msg.unread === 1)) {
                        chat.firstUnreadMsgId = msg.id;
                        break;
                    }
                }
            }

            if (chat.firstUnreadMsgId) {
                setTimeout(() => this.scrollToUnread(peerId), 50);
            } else {
                setTimeout(() => this.scrollToBottom(peerId), 50);
            }
            setTimeout(() => this.markChatAsRead(peerId), 150);
        } else {
            if (chat.position) {
                const newX = Math.min(window.innerWidth - minTabWidth - 10, chat.position.x + widthDiff);
                chat.position = {
                    x: newX,
                    y: Math.max(10, window.innerHeight - chatHeight)
                };
            }
        }

        this.saveState();
        this.render();
    }

    async loadOlderMessages(peerId) {
        const chat = this.openedChats.find(c => c.peerId === peerId);
        if (!chat || chat.isLoadingOlder || chat.isLoading) return;

        chat.isLoadingOlder = true;
        this.render();

        try {
            const offsetCount = chat.messages.filter(m => !String(m.id).startsWith('temp_')).length;

            const histRes = await window.OVKAPI.call('messages.getHistory', {
                peer_id: peerId,
                count: 15,
                offset: offsetCount,
                extended: 1
            });

            if (histRes && histRes.items && histRes.items.length > 0) {
                const olderMsgs = histRes.items.reverse();

                const existingIds = new Set(chat.messages.map(m => String(m.id)));
                const uniqueOlder = olderMsgs.filter(m => !existingIds.has(String(m.id)));

                const listEl = document.querySelector(`#fc_messages_${peerId}`);
                const prevScrollHeight = listEl ? listEl.scrollHeight : 0;
                const prevScrollTop = listEl ? listEl.scrollTop : 0;

                if (uniqueOlder.length > 0) {
                    chat.messages = [...uniqueOlder, ...chat.messages];
                }
                chat.hasMore = histRes.count > chat.messages.length;

                chat.isLoadingOlder = false;
                this.render();

                const updatedList = document.querySelector(`#fc_messages_${peerId}`) || listEl;
                if (updatedList && prevScrollHeight > 0) {
                    const scrollDiff = updatedList.scrollHeight - prevScrollHeight;
                    const oldBehavior = updatedList.style.scrollBehavior;
                    updatedList.style.scrollBehavior = 'auto';
                    updatedList.scrollTop = prevScrollTop + scrollDiff;
                    updatedList.style.scrollBehavior = oldBehavior;

                    requestAnimationFrame(() => {
                        if (updatedList) {
                            const newDiff = updatedList.scrollHeight - prevScrollHeight;
                            if (newDiff > 0) {
                                updatedList.scrollTop = prevScrollTop + newDiff;
                            }
                        }
                    });
                }
            } else {
                chat.hasMore = false;
                chat.isLoadingOlder = false;
                this.render();
            }
        } catch (e) {
            console.error("FastChats | loadOlderMessages error:", e);
            chat.isLoadingOlder = false;
            this.render();
        }
    }

    onTextChange(peerId, text) {
        const chat = this.openedChats.find(c => c.peerId === peerId);
        if (chat) {
            const maxLength = getMaxMessageTotalLength();
            chat.text = countMessageChars(text) > maxLength ? truncateMessageChars(text, maxLength) : text;
        }
    }

    async sendMessage(peerId) {
        const chat = this.openedChats.find(c => Number(c.peerId) === Number(peerId));
        if (!chat || !chat.text) return;
        const cleanText = chat.text.replace(/[\s\u200b\ufeff\u00a0]/g, '');
        if (!cleanText) return;

        const text = chat.text.trim();
        if (isMessageTooLong(text, getMaxMessageTotalLength())) {
            fastError(tr("message_is_too_long"));
            return;
        }

        const chunks = splitMessageText(text, getMaxMessageLength());
        if (chunks.length === 0) return;
        chat.text = "";
        this.render();

        for (let i = 0; i < chunks.length; i++) {
            const chunk = chunks[i];
            const randomId = Date.now() + i;

            const tempMsg = {
                id: `temp_${randomId}`,
                random_id: randomId,
                from_id: this.currentUserId,
                peer_id: peerId,
                text: chunk,
                date: Math.floor(Date.now() / 1000),
                out: 1,
                author_name: tr('you'),
                author_photo: this.currentUserAvatar
            };
            chat.messages.push(tempMsg);
            this.render();
            this.scrollToBottom(peerId);

            try {
                const sendRes = await window.OVKAPI.call('messages.send', {
                    peer_id: peerId,
                    message: chunk,
                    random_id: randomId
                });

                const realId = Number((sendRes && sendRes.response) || sendRes || randomId);
                tempMsg.id = realId;
            } catch (e) {
                console.error("FastChats | sendMessage error:", e);
                const errCode = Number(e?.error_code || e?.error?.error_code || 0);
                if ([18, 900, 901, 902, 915, 916, 917].includes(errCode)) {
                    chat.canWrite = false;
                    chat.cantWriteReason = errCode;
                    chat.cantWriteText = this.getCantWriteText(chat);
                    chat.messages = chat.messages.filter(m => m.id !== tempMsg.id);
                    this.render();
                    break;
                }
            }
        }
    }

    async sendSticker(peerId, stickerId, packId = null, stickerData = null) {
        const chat = this.openedChats.find(c => Number(c.peerId) === Number(peerId));
        if (!chat) return;

        if (!stickerData && typeof window.findStickerData === 'function') {
            stickerData = window.findStickerData(stickerId);
        }

        const sId = Number(stickerId);
        const pId = Number(packId || (stickerData ? stickerData.product_id : 0));
        const photo128 = stickerData?.photo_128 || (pId ? `/sticker/${pId}/${sId}_128.webp` : '');
        const photo256 = stickerData?.photo_256 || photo128;
        const photo512 = stickerData?.photo_512 || (pId ? `/sticker/${pId}/${sId}_512.webp` : photo128);

        const animUrl = stickerData?.animation_url || (stickerData?.animations && stickerData?.animations[0]?.url) || '';

        const stickerObj = {
            id: sId,
            sticker_id: sId,
            product_id: pId,
            photo_64: photo128,
            photo_128: photo128,
            photo_256: photo256,
            photo_352: photo512,
            photo_512: photo512,
            width: 512,
            height: 512,
            animation_url: animUrl || (stickerData?.is_animated && pId ? `/sticker/${pId}/${sId}_512.json` : ''),
            is_animated: Boolean(animUrl || stickerData?.is_animated),
            animations: stickerData?.animations || (animUrl ? [{ type: 'light', url: animUrl }] : []),
            images: stickerData?.images || [
                { url: photo128, width: 128, height: 128 },
                { url: photo256, width: 256, height: 256 },
                { url: photo512, width: 512, height: 512 }
            ]
        };

        const randomId = Date.now();
        const tempMsg = {
            id: `temp_${randomId}`,
            random_id: randomId,
            from_id: this.currentUserId,
            peer_id: peerId,
            text: "",
            date: Math.floor(Date.now() / 1000),
            out: 1,
            author_name: tr('you'),
            author_photo: this.currentUserAvatar,
            attachments: [{
                type: 'sticker',
                sticker: stickerObj
            }]
        };
        chat.messages.push(tempMsg);
        this.render();
        this.scrollToBottom(peerId);

        try {
            const sendRes = await window.OVKAPI.call('messages.send', {
                peer_id: peerId,
                attachment: 'sticker' + sId,
                random_id: randomId
            });

            const realId = Number((sendRes && sendRes.response) || sendRes || randomId);
            tempMsg.id = realId;
        } catch (e) {
            console.error("FastChats | sendSticker error:", e);
            const errCode = Number(e?.error_code || e?.error?.error_code || 0);
            if ([18, 900, 901, 902, 915, 916, 917].includes(errCode)) {
                chat.canWrite = false;
                chat.cantWriteReason = errCode;
                chat.cantWriteText = this.getCantWriteText(chat);
                chat.messages = chat.messages.filter(m => m.id !== tempMsg.id);
                this.render();
            }
        }
    }

    onKeyDown(e, peerId) {
        if ((e.key === "Enter" || e.which === 13) && !e.shiftKey) {
            e.preventDefault();
            this.sendMessage(peerId);
        }
    }

    scrollToBottom(peerId) {
        const el = document.querySelector(`#fc_messages_${peerId}`);
        if (el) {
            el.scrollTop = el.scrollHeight;
        }
    }

    scrollToUnread(peerId) {
        const el = document.querySelector(`#fc_unread_${peerId}`);
        const list = document.querySelector(`#fc_messages_${peerId}`);
        if (el && list) {
            el.scrollIntoView({ block: 'start' });
        } else {
            this.scrollToBottom(peerId);
        }
    }

    toggleOnlineWindow() {
        this.onlineWindow.isOpened = !this.onlineWindow.isOpened;

        if (this.onlineWindow.isOpened) {
            this.onlineWindow.position = null;
        }

        this.focusOnline();
        this.saveState();
        this.render();
    }

    closeOnlineWindow() {
        this.onlineWindow.isOpened = false;
        this.saveState();
        this.render();
    }

    onOnlineSearch(query) {
        this.onlineWindow.searchQuery = query;
        this.render();
    }

    onOnlineFriendClick(friend) {
        this.openChat(friend.id, false, true);
    }

    selectConversation(e, convo) {
        const uid = typeof convo === "number" ? convo : convo.id;
        this.openChat(uid, false, true);
    }

    isShown() {
        return this.isInserted;
    }

    show() {
        if (!this.shouldBeShown()) {
            this.hide();
            return;
        }
        const container = document.querySelector("#fastchats_container");
        if (container) {
            container.style.display = "flex";
        } else {
            this.insertSelf();
        }
    }

    hide() {
        const container = document.querySelector("#fastchats_container");
        if (container) {
            container.style.display = "none";
        }
    }

    updateSelf() {
        this.render();
    }

    async update() {
        //await this.loadOnlineFriends(); too much
        this.render();
    }

    async onNewMessage(msg) {
        if (!msg) return;

        const currentUserId = Number(this.currentUserId || (window.openvk ? window.openvk.current_id : 0));
        const rawPeer = (msg.data && (msg.data.peer_id || msg.data.peer)) || msg.peer_id || msg.peer || msg.from_id || (msg.data && msg.data.from_id) || 0;
        const peerId = Number(rawPeer);
        if (!peerId || peerId >= 2000000000) return;

        const msgFlags = Number((msg.data && msg.data.flags) || msg.flags || 0);
        const isOut = Boolean((msgFlags & 2) || (typeof msg.isOut === 'function' && msg.isOut()) || (typeof msg.isMine === 'function' && msg.isMine()) || msg.out === 1);

        const fromId = isOut ? currentUserId : Number((msg.data && msg.data.from_id) || msg.from_id || peerId);
        const msgId = Number((msg.data && msg.data.id) || msg.id || Date.now());
        const msgCmid = Number((msg.data && (msg.data.conversation_message_id || msg.data.local_id)) || msg.conversation_message_id || msg.local_id || 0);
        const text = (msg.data && msg.data.text) || (typeof msg.getText === 'function' ? msg.getText() : '') || msg.text || msg.body || '';
        const date = Number((msg.data && msg.data.date) || msg.date || Math.floor(Date.now() / 1000));
        const randomId = Number((msg.data && msg.data.random_id) || msg.random_id || 0);

        let chat = this.openedChats.find(c => Number(c.peerId) === peerId);

        if (chat) {
            // De-duplicate outgoing messages
            if (isOut) {
                const existing = chat.messages.find(m =>
                    (Number(m.id) === msgId) ||
                    (randomId && Number(m.random_id) === randomId) ||
                    (m.out === 1 && m.text === text && Math.abs(date - m.date) < 30)
                );

                if (existing) {
                    existing.id = msgId;
                    if (msgCmid) existing.conversation_message_id = msgCmid;
                    if (randomId) existing.random_id = randomId;
                    const newAtts = (msg.data && msg.data.attachments) || msg.attachments || [];
                    if (newAtts && newAtts.length > 0 && (!existing.attachments || existing.attachments.length === 0)) {
                        existing.attachments = newAtts;
                    }
                    this.render();
                    return;
                }
            } else {
                if (chat.messages.some(m => Number(m.id) === msgId)) {
                    return;
                }
            }

            chat.messages.push({
                id: msgId,
                conversation_message_id: msgCmid,
                from_id: fromId,
                peer_id: peerId,
                text: text,
                date: date,
                out: isOut ? 1 : 0,
                read_state: isOut ? 1 : 0,
                author_name: isOut ? tr('you') : chat.title,
                author_photo: isOut ? this.currentUserAvatar : chat.photo,
                attachments: (msg.data && msg.data.attachments) || msg.attachments || []
            });

            const isTabVisible = (typeof document === "undefined") || !document.hidden;

            if (!isOut) {
                if (!chat.isMinimized && isTabVisible) {
                    setTimeout(() => this.markChatAsRead(peerId), 200);
                } else {
                    chat.unreadCount = (chat.unreadCount || 0) + 1;
                    if (!chat.firstUnreadMsgId) {
                        chat.firstUnreadMsgId = msgId;
                    }
                }
            }

            this.render();
            if (!chat.isMinimized) {
                this.scrollToBottom(peerId);
            }
        } else if (!isOut && this.shouldBeShown() && Number(peerId) < 2000000000) {
            await this.openChat(peerId, true, true);
            const openedChat = this.openedChats.find(c => Number(c.peerId) === peerId);
            if (openedChat) {
                const conv = window.im?.conversations?._findConv(peerId);
                openedChat.unreadCount = Math.max(1, Number(conv?.unread_count || 1));
                this.render();
            }
        }
    }

    onEditMessage(peerId, msgId, text) {
        const chat = this.openedChats.find(c => Number(c.peerId) === Number(peerId));
        if (chat && chat.messages) {
            const msg = chat.messages.find(m => Number(m.id) === Number(msgId));
            if (msg) {
                msg.text = text;
                this.render();
            }
        }
    }

    onReadIncome(peerId, localId, unreadRemaining) {
        const chat = this.openedChats.find(c => Number(c.peerId) === Number(peerId));
        if (chat) {
            if (typeof unreadRemaining === 'number') {
                chat.unreadCount = unreadRemaining;
            } else if (chat.unreadCount > 0) {
                chat.unreadCount = 0;
            }
            if (chat.unreadCount === 0) {
                chat.firstUnreadMsgId = null;
            }
            if (chat.messages) {
                chat.messages.forEach(m => {
                    const mCmid = Number(m.conversation_message_id || m.local_id || 0);
                    if (m.out !== 1 && mCmid > 0 && mCmid <= localId) {
                        m.read_state = 1;
                        if (m.data) m.data.read_state = 1;
                    }
                });
            }
            this.render();
        }
    }

    onReadOutcome(peerId, localId) {
        const chat = this.openedChats.find(c => Number(c.peerId) === Number(peerId));
        if (chat) {
            if (chat.messages) {
                chat.messages.forEach(m => {
                    const mCmid = Number(m.conversation_message_id || m.local_id || 0);
                    if (m.out === 1 && mCmid > 0 && mCmid <= localId) {
                        m.read_state = 1;
                        if (m.data) m.data.read_state = 1;
                    }
                });
            }
            this.render();
        }
    }

    setUserOnline(userId, isOnline) {
        const friend = this.onlineWindow.friends.find(f => f.id === userId);
        if (friend) {
            friend.online = isOnline ? 1 : 0;
            if (!isOnline) {
                friend.last_seen = { time: Math.floor(Date.now() / 1000) };
            }
            this.render();
        } else if (isOnline) {
            this.loadOnlineFriends();
        }
    }

    onEscapePressed() {
        // Find focused chat to minimize
        const focusedChat = this.openedChats.find(c => c.isFocused && !c.isMinimized);
        if (focusedChat) {
            focusedChat.isMinimized = true;
            this.saveState();
            this.render();
            return;
        }

        if (this.onlineWindow.isFocused && this.onlineWindow.isOpened) {
            this.onlineWindow.isOpened = false;
            this.saveState();
            this.render();
        }
    }

    toggleShowAllOnline() {
        this.onlineWindow.showAll = !this.onlineWindow.showAll;
        this.render();
    }

    render() {
        const container = document.querySelector("#fastchats_container");
        if (!container) return;

        if (!this.shouldBeShown()) {
            container.style.display = "none";
            return;
        }

        container.style.display = "flex";

        preactRender(html`
            <${FastChatsRoot}
                onlineWindow=${this.onlineWindow}
                openedChats=${this.openedChats}
                currentUserId=${this.currentUserId}
                currentUserAvatar=${this.currentUserAvatar}
                onOnlineSearch=${(q) => this.onOnlineSearch(q)}
                onOnlineFriendClick=${(f) => this.onOnlineFriendClick(f)}
                onOnlineToggle=${() => this.toggleOnlineWindow()}
                onOnlineClose=${() => this.closeOnlineWindow()}
                onOnlineFocus=${() => this.focusOnline()}
                onOnlineMove=${(pos) => this.moveOnline(pos)}
                onOnlineToggleShowAll=${() => this.toggleShowAllOnline()}
                onChatToggle=${(id) => this.toggleChat(id)}
                onChatClose=${(id) => this.closeChat(id)}
                onChatLoadOlder=${(id) => this.loadOlderMessages(id)}
                onChatTextChange=${(id, txt) => this.onTextChange(id, txt)}
                onChatSend=${(id) => this.sendMessage(id)}
                onChatKeyDown=${(e, id) => this.onKeyDown(e, id)}
                onChatFocus=${(id) => this.focusChat(id)}
                onChatMove=${(id, pos) => this.moveChat(id, pos)}
            />
        `, container);
    }

    markChatAsRead(peerId) {
        if (typeof document !== "undefined" && (document.hidden || (typeof document.hasFocus === "function" && !document.hasFocus()))) {
            return;
        }

        const chat = this.openedChats.find(c => Number(c.peerId) === Number(peerId));
        if (!chat || chat.isMinimized) return;

        // debounce
        if (chat._readThrottleTimer) return;
        chat._readThrottleTimer = setTimeout(() => {
            chat._readThrottleTimer = null;
        }, 400);

        const box = document.querySelector(`.fc_chat_box[data-peer-id="${peerId}"]`);
        const list = box ? box.querySelector('.fc_messages_list') : null;
        if (!list) return;

        const listRect = list.getBoundingClientRect();
        const msgRows = list.querySelectorAll('.fc_msg_row[data-msg-id]');
        let maxVisibleId = 0;
        let maxVisibleCmid = 0;

        const isScrolledToBottom = (list.scrollHeight - list.scrollTop - list.clientHeight) < 60;

        if (isScrolledToBottom && chat.messages && chat.messages.length > 0) {
            for (let i = chat.messages.length - 1; i >= 0; i--) {
                const m = chat.messages[i];
                if (m && m.out !== 1 && !String(m.id).startsWith('temp_')) {
                    maxVisibleId = Number(m.id || 0);
                    maxVisibleCmid = Number(m.conversation_message_id || m.local_id || 0);
                    break;
                }
            }
        } else {
            msgRows.forEach(row => {
                const rect = row.getBoundingClientRect();
                if (rect.bottom >= listRect.top && rect.top <= listRect.bottom + 15) {
                    const id = Number(row.getAttribute('data-msg-id'));
                    if (id && !String(id).startsWith('temp_')) {
                        const msgData = chat.messages ? chat.messages.find(m => Number(m.id) === id) : null;
                        if (msgData && msgData.out !== 1) {
                            if (id > maxVisibleId) {
                                maxVisibleId = id;
                            }
                            const cmid = Number(msgData.conversation_message_id || msgData.local_id || 0);
                            if (cmid > maxVisibleCmid) {
                                maxVisibleCmid = cmid;
                            }
                        }
                    }
                }
            });
        }

        if (!maxVisibleId || maxVisibleId <= (chat.lastReadMarkedId || 0)) {
            return;
        }

        chat.lastReadMarkedId = maxVisibleId;

        window.OVKAPI.call('messages.markAsRead', {
            peer_id: peerId,
            start_message_id: maxVisibleId
        }).then(() => {
            chat.unreadCount = 0;
            chat.firstUnreadMsgId = null;
            if (chat.messages) {
                chat.messages.forEach(m => {
                    const mId = Number(m.id || 0);
                    const mCmid = Number(m.conversation_message_id || m.local_id || 0);
                    if (m.out !== 1 && (mId <= maxVisibleId || (maxVisibleCmid > 0 && mCmid <= maxVisibleCmid))) {
                        m.read_state = 1;
                        if (m.data) m.data.read_state = 1;
                    }
                });
            }
            const conv = window.im?.conversations?._findConv?.(peerId);
            if (conv) {
                conv.unread_count = 0;
                if (conv._conversation) conv._conversation.unread_count = 0;
                if (maxVisibleCmid > 0) {
                    if (conv.peer) conv.peer.in_read_cmid = Math.max(conv.peer.in_read_cmid || 0, maxVisibleCmid);
                    if (conv._conversation) conv._conversation.in_read_cmid = Math.max(conv._conversation.in_read_cmid || 0, maxVisibleCmid);
                }
                if (maxVisibleId > 0) {
                    if (conv.peer) conv.peer.in_read = Math.max(conv.peer.in_read || 0, maxVisibleId);
                    if (conv._conversation) conv._conversation.in_read = Math.max(conv._conversation.in_read || 0, maxVisibleId);
                }
            }
            if (window.im?.events?.updateGlobalUnreadCounter) {
                window.im.events.updateGlobalUnreadCounter();
            }
            this.render();
        }).catch((err) => {
            imLog.error("FastChats markAsRead error:", err);
            chat.lastReadMarkedId = 0;
        });
    }
}

// Global Esc key listener and tab visibility listener for fastchats
if (!window._fc_esc_inited) {
    window._fc_esc_inited = true;
    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape") {
            if (window.im && window.im.fastChats) {
                window.im.fastChats.onEscapePressed();
            }
        }
    });

    const onFcVisibilityChange = () => {
        setTimeout(() => {
            if (typeof document !== "undefined" && !document.hidden && (typeof document.hasFocus === "function" ? document.hasFocus() : true)) {
                if (window.im && window.im.fastChats && Array.isArray(window.im.fastChats.openedChats)) {
                    window.im.fastChats.openedChats.forEach(c => {
                        if (!c.isMinimized) {
                            if (c._readThrottleTimer) {
                                clearTimeout(c._readThrottleTimer);
                                c._readThrottleTimer = null;
                            }
                            c.lastReadMarkedId = 0;
                            window.im.fastChats.markChatAsRead(c.peerId);
                        }
                    });
                }
            }
        }, 60);
    };
    document.addEventListener("visibilitychange", onFcVisibilityChange);
    window.addEventListener("focus", onFcVisibilityChange);
}

export function updateFaviconBadge(count) {
    count = Number(count) || 0;
    const isMuteAll = (localStorage.getItem("tw.im.mute_all") ?? "0") === "1";

    if (isMuteAll) {
        count = 0;
    }

    if (window.Favicon) {
        window.Favicon.setIm(count);
    } else if (typeof setFavicon === 'function') {
        setFavicon(count > 0 ? (count > 9 ? 'im9+' : `im${count}`) : null);
    }
}


(async () => {
    if (window.openvk.current_id == 0) {
        return;
    }

    window.im_class = InstantMessagesAndRelated;

    if (window.im == null) {
        window.im_variants = new IMVariants();
        window.im_variants.add(new InstantMessagesAndRelated());
        window.im_variants.setByIndex(0);
    }

    if (!isImWarningRemoved()) {
        return;
    }

    await window.im.init();

    if (window.im?.state && typeof window.im.state.updatePinnedGroupsCounters === "function") {
        window.im.state.updatePinnedGroupsCounters();
    }

    if (!window.im.state.is_opened && window.router && !window.router.isAjaxDisabled()) {
        window.im.state._resolvePosition(null);
    }
})()
