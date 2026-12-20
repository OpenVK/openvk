//import { getMaxMessageLength, getMaxMessageTotalLength, isMessageTooLong, splitMessageText, trimMessageText } from "../limits.js";
const { getMaxMessageLength, getMaxMessageTotalLength, isMessageTooLong, splitMessageText, trimMessageText } = await es6import_Im(import.meta.url, "../limits.js");
//import { ChatMessage, ChatGeneralForm, Draft } from '../components/messages.js';
const { ChatMessage, ChatGeneralForm, Draft } = await es6import_Im(import.meta.url, "../components/messages.js");
//import { Conversation } from './conversations.js';
const { Conversation } = await es6import_Im(import.meta.url, "./conversations.js");
const { MessageListView } = await es6import_Im(import.meta.url, "../components/message.js");
//import { ErrorConversation, WriteBar, ActionsBar, PeerWindow, InputArea, PeerTabsView, TopicConversationChat, PinnedMessageBar } from "../components/common.js"
const { ErrorConversation, WriteBar, ActionsBar, PeerWindow, InputArea, PeerTabsView, TopicConversationChat, PeerInfoView } = await es6import_Im(import.meta.url, "../components/common.js");
//import { IMTab, IMPage } from './page.js';
const { IMTab, IMPage } = await es6import_Im(import.meta.url, "./page.js");
const { ScrollPosition, MessageChunk } = await es6import_Im(import.meta.url, "../components/partition.js");
const { openCalendarModal, CalendarComponent } = await es6import_Im(import.meta.url, "../components/calendar.js");
const { html, render } = await es6import_Im(import.meta.url, "../components/render.js");
const { imLog } = await es6import_Im(import.meta.url, "../logger.js");

export class Messenger {
    static MAX_SELECTED_MESSAGES = 100;

    constructor(im = null) {
        this.im = im;
        this.is_showing_profile = false;
        this.is_loading = false;
        this.had_more_one_tab = false;
        this.is_switching = false;

        this.currentDraft = '';
        this.prevDraft = null;
        this.prevAtts_1 = null;
        this.prevAtts_2 = null;
        this.drafts = {};
        this.scrolls = {};

        this.opened_tabs = [];
        this.currentChatId = null;
        this.selected_messages = [];

        this.toggled_peer_obj = null;

        this._replyTo = null;
        this._editMsg = null;
        this._typingStarted = null;
        this._window = null;

        this.mentionActive = false;
        this.mentionMatches = [];
        this.mentionSelectedIndex = 0;
        this.mentionQuery = "";
        this.mentionTriggerPos = -1;
    }

    reset() {
        this.opened_tabs = [];
        this.currentChatId = null;
        this.selected_messages = [];
        this.currentDraft = '';
        this.prevDraft = null;
        this.prevAtts_1 = null;
        this.prevAtts_2 = null;
        this.drafts = {};
        this.scrolls = {};
        this._replyTo = null;
        this._editMsg = null;
        this._typingStarted = null;
        this.toggled_peer_obj = null;
        this.mentionActive = false;
        this.mentionMatches = [];
        this.mentionSelectedIndex = 0;
        this.mentionQuery = "";
        this.mentionTriggerPos = -1;
        const win = this.getWindow();
        if (win && typeof win.reset === 'function') {
            win.reset();
        }
    }

    getWindow() {
        return this._window || window.im?.getTab("messenger")?.render_class || null;
    }

    afterFirstRender() {
        const current_chat = this.getCurrentChat();
        if (current_chat != null && current_chat.draft) {
            imLog("Messenger | Scroll from tab");
            const win = this.getWindow();
            if (win) {
                current_chat.draft.loadScroll(win);
            }
        }
        setTimeout(() => {
            this.getWindow()?._checkAndFillUnderflow?.();
        }, 150);
    }

    get view() { return this.getWindow(); }

    update() {
        try {
            const win = this.getWindow();
            if (win && typeof win._triggerUpdate === 'function') {
                return win._triggerUpdate();
            }
        } catch (e) {
            console.error(e);
        }
    }

    async selectConversation(convo, scrollToEnd = false, newDraft = true, forwarded = null) {
        const oldId = Number(this.currentChatId);
        if (convo == null) {
            throw new Error();
        }

        const hadUnread = Boolean((convo.unread_count > 0) || !convo.isRead());

        if (this.getWindow()) {
            const win = this.getWindow();
            win._lastMarkedReadId = 0;
            win._lastMarkedReadCmid = 0;
            win._pendingReadId = 0;
            win._pendingReadCmid = 0;
            if (typeof win._clearUnreadSpacing === 'function') {
                win._clearUnreadSpacing();
            }
            if (win._readObserver) {
                win._readObserver.disconnect();
                win._readObserver = null;
            }
            if (win._readTimer) {
                clearTimeout(win._readTimer);
                win._readTimer = null;
            }
        }

        if (window.im.state.is_debug) {
            imLog("Selected conversation:", convo);
        }

        this.setChat(convo);
        const tab = await window.im.openTabByName("messenger");

        try {
            await tab.render();
        } catch (e) { console.error(e); }

        if (!convo.peer.isMessagesInited() || hadUnread) {
            try {
                await tab.render();

                const unreadCount = Number(convo.unread_count || convo._conversation?.unread_count || 0);
                const effectiveUnread = Math.max(unreadCount, hadUnread ? 1 : 0);
                const count = 25;
                const offset = hadUnread ? Math.max(0, effectiveUnread - (count - 5)) : 0;
                const isAtEnd = (offset === 0);

                if (hadUnread && offset > 0) {
                    convo.peer._chunks.chunks = [];
                    convo.peer._chunks._map = new Map();
                    convo.peer._chunks._messagesInited = false;
                    convo.peer._chunks._cachedMessages = undefined;
                    convo.peer._chunks.invalidateCache = true;

                    const unreadChunk = new MessageChunk([], true, count);
                    unreadChunk._direction = 'center';
                    await unreadChunk.fetch({
                        peer_id: convo.peer.id,
                        offset: offset,
                        count: count,
                        extended: 1
                    });

                    convo.peer._chunks.appendChunk(unreadChunk, true);
                    convo.peer._chunks._messagesInited = true;

                    const sp = new ScrollPosition(convo.peer);
                    sp.direction = "any";
                    sp.reachedNewestPosition = false;
                    sp.reachedOldestPosition = (unreadChunk.messages.length < count);
                    convo._scroll = sp;
                    sp._invalidateCache();
                } else if (!convo.peer.isMessagesInited() || hadUnread) {
                    if (hadUnread) {
                        convo.peer._chunks.chunks = [];
                        convo.peer._chunks._map = new Map();
                        convo.peer._chunks._messagesInited = false;
                        convo.peer._chunks._cachedMessages = undefined;
                        convo.peer._chunks.invalidateCache = true;
                        convo.getEndScrollPosition().recenter(null);
                    }
                    await convo.getEndScrollPosition().loadOlder();
                    convo._scroll = convo.getEndScrollPosition();
                }

                convo.getScrollPosition()?.result?.();
            } catch (e) { // может быть и broker failure.
                console.error("IM | selectConversation load error:", e);
            }

            if (scrollToEnd == true && !hadUnread) {
                this.getWindow()._scrollToEnd();
            }
        }

        if (convo.peer) {
            let firstUnread = null;
            const sp = convo.getScrollPosition();
            const dayChunks = sp?.getDayDividedMessages?.() || [];
            for (const chunk of dayChunks) {
                for (const msg of chunk.messages) {
                    if (msg && !msg.isMine() && !msg.isRead()) {
                        firstUnread = msg;
                        break;
                    }
                }
                if (firstUnread) break;
            }
            const firstUnreadId = firstUnread ? (firstUnread.id || firstUnread.conversation_message_id) : null;
            if (firstUnreadId) {
                convo.peer._firstUnreadMsgId = firstUnreadId;
                if (sp) sp.relyMessageId = Number(firstUnreadId);
            } else if (!hadUnread) {
                convo.peer._firstUnreadMsgId = null;
            }
        }

        try {
            await tab.render();
            tab.showTab(null, true);
        } catch (e) { console.error(e); }
        const newId = Number(this.currentChatId);

        if (oldId != newId) {
            try {
                this._clearAttachments();
                this.removeReply();
                this.cancelEdit();
                this.removeForwarded();

                let draft = this.getCurrentChat()?.draft;
                if (!draft && newDraft == true) {
                    draft = new Draft();
                }

                if (draft) {
                    draft.loadToPage(this.getWindow());
                }
                this.update();
                this.getWindow().updUrl();
            } catch (e) {
                console.error(e);
            }
        }

        this.setForwarded(forwarded);
        if (forwarded != null) {
            await tab.render();
        }

        if (window.im.state.isFastchat) {
            window.im.fastChats.update();
        }

        if (convo.peer?._firstUnreadMsgId) {
            this.scrollToUnread();
        } else {
            this.getWindow()?._scrollToEnd?.();
        }

        setTimeout(() => {
            const win = this.getWindow();
            if (win) {
                win._setupReadObserver();
                win._checkVisibleUnreadImmediate();
            }
        }, 100);

        setTimeout(() => {
            this.getWindow()?._checkAndFillUnderflow?.();
        }, 150);
    }

    async selectConversationByPeerId(id) {
        let convo = null;
        try {
            convo = await window.im.conversations._findConvFromApi(id, false, false);

            if (!convo) {
                console.error("can't find convo with id", id);
                throw new Error("Not found conversation with id ", id);
            }
        } catch (e) {
            fastError(String(e));
            return;
        }

        await this.selectConversation(convo);
    }

    setChat(convo, pushstate = true) {
        const oldId = Number(this.currentChatId);

        try {
            const cur = this.getCurrentChat();
            if (cur && typeof cur.setDraft === 'function') {
                const win = this.getWindow();
                if (win) {
                    cur.setDraft(Draft.fromPage(win));
                }
            }
            const win = this.getWindow();
            if (win) {
                win.is_loading = false;
                win._scrollTicking = false;
                win.currentVisibleDate = null;
                win._lastMarkedReadId = 0;
                win._lastMarkedReadCmid = 0;
                win._pendingReadId = 0;
                win._pendingReadCmid = 0;
            }
        } catch (e) {
            console.error(e);
        }

        if (!this.hasChat(convo)) {
            this.addChat(convo);
        }

        this.unselectAll();
        this.selectChat(convo);

        const newId = Number(this.currentChatId);

        if (this.opened_tabs.length > 1) {
            this.had_more_one_tab = true;
        }
    }

    addChat(conv) {
        // console.trace()
        if (window.im.state.isFastchat) {
            window.im.fastChats.pinPeer(conv);
        }

        this.opened_tabs.push(conv);
    }

    selectChat(conv) {
        if (!conv) return;
        let id = this.opened_tabs.indexOf(conv);
        if (id === -1) {
            const convPeerId = Number(conv.peer?.id || conv.id);
            id = this.opened_tabs.findIndex(item => convPeerId && Number(item.peer?.id || item.id) === convPeerId);
            if (id !== -1) {
                this.opened_tabs[id] = conv;
            }
        }
        if (id === -1) {
            console.error("can't find convo in tab", conv);
            return;
        }

        this.currentChatId = id;
    }

    hasChat(conv) {
        if (!conv) return false;
        imLog("hasChat:", this.opened_tabs, conv);
        const convPeerId = Number(conv.peer?.id || conv.id);
        return this.opened_tabs.some(item => item === conv || (convPeerId && Number(item.peer?.id || item.id) === convPeerId));
    }

    getTabsCount() {
        return this.opened_tabs.length;
    }

    getChatWith(chat_general_form) {
        if (!chat_general_form) return null;
        const targetId = Number(chat_general_form.id || chat_general_form.peer?.id);
        let found = this.opened_tabs.find(item => Number(item.peer?.id || item.id) === targetId);
        if (found) return found;

        if (window.im?.conversations?.convs) {
            found = window.im.conversations.convs.find(item => Number(item.peer?.id || item.id) === targetId);
            if (found) return found;
        }

        return new Conversation({ 'peer': chat_general_form });
    }

    getCurrentChat() {
        if (this.currentChatId === null || this.currentChatId === undefined) return null;
        return this.opened_tabs[this.currentChatId] || null;
    }

    async closeChat(conv, page) {
        let idx = this.opened_tabs.indexOf(conv);
        if (idx === -1) {
            const convPeerId = Number(conv?.peer?.id || conv?.id);
            idx = this.opened_tabs.findIndex(item => convPeerId && Number(item.peer?.id || item.id) === convPeerId);
        }
        if (idx === -1) return;

        const currentConv = this.getCurrentChat();
        const wasCurrent = Boolean(currentConv && (
            currentConv === conv ||
            Number(currentConv.peer?.id || currentConv.id) === Number(conv?.peer?.id || conv?.id)
        ));

        this.opened_tabs.splice(idx, 1);

        imLog("closeChat:", idx, "remaining tabs:", this.opened_tabs.length);

        if (this.opened_tabs.length === 0) {
            this.currentChatId = null;
            if (typeof window.im !== 'undefined') {
                if (window.im.updateTabs) {
                    window.im.updateTabs();
                }
                if (window.im.state?.is_compact_mode_enabled) {
                    await window.im.openTabByName("messenger");
                    const messengerTab = window.im.tabs?.find(t => t.getPageId() === "messenger");
                    if (messengerTab && messengerTab.render_class) {
                        messengerTab.render_class.update();
                    }
                } else {
                    await window.im.openTabByName("conversations");
                }
            }
            return;
        }

        if (wasCurrent) {
            const nextIdx = Math.min(idx, this.opened_tabs.length - 1);
            const nextConv = this.opened_tabs[nextIdx];
            this.currentChatId = nextIdx;
            if (nextConv) {
                await this.selectConversation(nextConv);
            }
            if (typeof window.im !== 'undefined' && window.im.updateTabs) {
                window.im.updateTabs();
            }
        } else {
            this.currentChatId = this.opened_tabs.indexOf(currentConv);
            if (this.currentChatId === -1 || this.currentChatId >= this.opened_tabs.length) {
                this.currentChatId = 0;
            }
            if (page && typeof page.update === 'function') {
                page.update();
            } else {
                this.update();
            }
            if (typeof window.im !== 'undefined' && window.im.updateTabs) {
                window.im.updateTabs();
            }
        }
    }

    async setWriting() {
        const curConvo = window.im?.state?.getCurrentConvo();
        if (!curConvo) return;

        const params = {
            "type": "typing",
            "peer_id": curConvo.id,
        };
        const gid = window.im.state.getId();
        if (gid < 0) {
            params["group_id"] = Math.abs(gid);
        }

        imLog('IM | setWriting called');
        try {
            await window.OVKAPI.call("messages.setActivity", params);
        } catch (e) {
            console.error(e);
        }
    }

    async sendToCurrentCorresponder() {
        const view = this.getWindow();
        let text = view ? (view.getCurrentText() || '') : '';
        const reply_to = this.replyTo;
        const forwarded_msg = this.forwarded_msg;
        let reply_param = null;
        let attachments_list = null;
        const corresponder = window.im?.state?.getCurrentConvo();
        if (!corresponder || !corresponder.peer) return;

        const attachments = collect_attachments(u('.messenger-app--input---messagebox'));
        if (attachments.length > 0) { attachments_list = attachments; }
        if (reply_to) { reply_param = reply_to; }

        const cleanText = text.replace(/[\s\u200b\ufeff\u00a0\u200c\u200d]/g, '');
        if (!cleanText) {
            text = '';
        } else {
            text = trimMessageText(text);
        }
        if (!text && !attachments_list && !reply_param && (!forwarded_msg || forwarded_msg.length === 0)) {
            return;
        }
        if (isMessageTooLong(text, getMaxMessageTotalLength())) {
            fastError(tr("message_is_too_long"));
            return;
        }

        const chunks = splitMessageText(text, getMaxMessageLength());
        if (chunks.length <= 1) {
            const msg = new ChatMessage({
                'from_id': window.im.state.getOperator().id,
                'peer_id': corresponder.id,
                'date': Math.round((new Date()).getTime() / 1000),
                "is_sending": true,
            });
            if (attachments_list) msg.has_not_loaded_attachments = true;
            msg._guessSender();
            msg.setText(text);
            return await corresponder.peer.sendMessage(msg, reply_param, attachments_list, null, () => {
                view?._scrollToEnd?.();
            }, forwarded_msg);
        }

        const total = chunks.length;
        const operator = window.im.state.getOperator();
        for (let i = 0; i < total; i++) {
            const isLast = i === total - 1;
            const msg = new ChatMessage({
                'from_id': operator.id,
                'peer_id': corresponder.id,
                'date': Math.round((new Date()).getTime() / 1000),
                'is_sending': true,
            });
            if (isLast && attachments_list) msg.has_not_loaded_attachments = true;
            msg._guessSender();
            msg.setText(chunks[i]);

            const sent = await corresponder.peer.sendMessage(
                msg,
                isLast ? reply_param : null,
                isLast ? attachments_list : null,
                null,
                () => {
                    view?._scrollToEnd?.();
                },
                isLast ? forwarded_msg : null
            );
            if (sent === false) break;
        }
    }

    async viewMedia(media_type = "pinned") { }
    async viewPinned(event, convo) {
        if (event && event.target && event.target.classList) {
            event.target.classList.add("lagged");
        }
        if (!convo.hasPinned()) {
            console.error("IM | Messenger | No pinned");
            return;
        }

        await this.view.goToMessage({
            peer_id: convo.id,
            id: convo.getPinnedMessageId()
        });
        if (event && event.target && event.target.classList) {
            event.target.classList.remove("lagged");
        }
    }

    async showPinnedModal(convo) {
        let pinMsg = convo ? convo.getPinnedMessageObject() : null;
        if (!pinMsg) return;

        const peer = convo.peer;
        const sender = pinMsg.sender || window.im?.cached_profiles?._findCachedProfileById(pinMsg.from_id);
        const senderName = sender ? sender.getName(false, true) : (tr("user") + " " + pinMsg.from_id);
        const senderAva = sender ? sender.getAvatar("mid") : "/assets/packages/static/openvk/img/camera_100.png";
        const senderUrl = sender ? sender.getPageUrl() : "javascript:void(0);";
        const formattedDate = pinMsg.getDate(2) + " " + pinMsg.getDate(0);
        const formattedText = pinMsg.getText(false);

        let attachmentsHtml = "";
        const atts = pinMsg.getAttachments();
        if (atts && atts.length > 0) {
            attachmentsHtml = `<div class="attachments pinned-message-attachments">`;
            for (const att of atts) {
                if (att.photo) {
                    const src = att.photo.photo_604 || att.photo.photo_130 || att.photo.photo_75 || att.photo.link;
                    attachmentsHtml += `<div class="pinned-message-attachment-item"><img src="${src}" class="pinned-message-attachment-img" /></div>`;
                } else if (att.video) {
                    attachmentsHtml += `<div class="pinned-message-attachment-item"><b>${tr("chat_media_video")}:</b> ${escapeHtml(att.video.title || "")}</div>`;
                } else if (att.audio) {
                    attachmentsHtml += `<div class="pinned-message-attachment-item"><b>${tr("chat_media_audio")}:</b> ${escapeHtml(att.audio.artist || "")} - ${escapeHtml(att.audio.title || "")}</div>`;
                } else if (att.doc) {
                    attachmentsHtml += `<div class="pinned-message-attachment-item"><b>${tr("chat_media_doc")}:</b> <a href="${att.doc.url}" target="_blank">${escapeHtml(att.doc.title || "")}</a></div>`;
                }
            }
            attachmentsHtml += `</div>`;
        }

        const bodyHtml = `
            <div class="pinned-message-modal-content">
                <div class="pinned-message-modal-inner">
                    <a href="${senderUrl}" class="pinned-message-sender-link">
                        <img src="${senderAva}" class="ava pinned-message-ava" />
                    </a>
                    <div class="pinned-message-body">
                        <div class="pinned-message-header">
                            <a href="${senderUrl}" class="pinned-message-author">${escapeHtml(senderName)}</a>
                            <span class="pinned-message-date">${formattedDate}</span>
                        </div>
                        <div class="normalText pinned-message-text">
                            ${formattedText}
                        </div>
                        ${attachmentsHtml}
                    </div>
                </div>
            </div>
        `;

        const buttons = [tr("chat_view_pinned_single")];
        const callbacks = [
            async () => {
                await this.view.goToMessage({
                    id: pinMsg.id || convo.getPinnedMessageId(),
                    peer_id: convo.id
                });
            }
        ];

        const canUnpin = (peer && typeof peer.can === 'function' && peer.can("pin")) || (pinMsg && typeof pinMsg.can === 'function' && pinMsg.can("pin"));
        if (canUnpin) {
            buttons.push(tr("unpin_message"));
            callbacks.push(async () => {
                await this.unpinMessage(convo);
            });
        }

        buttons.push(tr("close"));
        callbacks.push(Function.noop);

        new CMessageBox({
            title: tr("pinned_message"),
            body: bodyHtml,
            buttons: buttons,
            callbacks: callbacks,
            close_on_buttons: true,
            unique_name: "pinned_message_box"
        });
    }

    async unpinMessage(convo, confirm = true) {
        if (!convo) return;

        const doUnpin = async () => {
            try {
                const peerId = convo.peer ? convo.peer.id : convo.id;
                const params = { "peer_id": peerId };
                if (window.im.usage_type == "group") {
                    params["group_id"] = Math.abs(window.im.state.getOperator().id);
                }
                await window.OVKAPI.call("messages.unpin", params);
                if (typeof convo.setPinnedMessage === 'function') {
                    convo.setPinnedMessage(null);
                }
                if (convo._conversation) {
                    convo._conversation.current_pinned_message = null;
                    convo._conversation.pinned_message = null;
                    if (convo._conversation.chat_settings) {
                        convo._conversation.chat_settings.pinned_message = null;
                    }
                }
                if (convo.peer && convo.peer.data) {
                    convo.peer.data.pinned_message = null;
                    convo.peer.data.current_pinned_message = null;
                    if (convo.peer.data.chat_settings) {
                        convo.peer.data.chat_settings.pinned_message = null;
                    }
                }
                this.update();
            } catch (e) {
                fastError(String(e));
                console.error(e);
            }
        };

        if (confirm) {
            new CMessageBox({
                title: tr("confirm"),
                body: tr("unpin_button_click"),
                buttons: [tr("yes"), tr("no")],
                callbacks: [
                    async () => { await doUnpin(); },
                    Function.noop
                ],
                close_on_buttons: true
            });
        } else {
            await doUnpin();
        }
    }

    /* Selectness */

    selectMessage(msg) {
        this.selected_messages.push(msg.id);
        this.update();
    }

    unselectAll() {
        this.selected_messages = [];
        if (window.im?.state?.is_compact_mode_enabled) {
            const convTab = window.im.tabs?.find(t => t.getPageId() === "conversations");
            if (convTab && convTab.options?.forward) {
                convTab.options.forward = null;
                if (convTab.render_class) {
                    convTab.render_class.options.forward = null;
                    convTab.render_class.update();
                }
            }
        }
        this.update();
    }

    unselectMessage(msg) {
        const idx = this.selected_messages.indexOf(msg.id);
        if (idx !== -1) this.selected_messages.splice(idx, 1);
        this.update();
    }

    isMessageSelected(msg) {
        return this.selected_messages.indexOf(msg.id) !== -1;
    }

    get selected_messages_objs() {
        let objs = [];
        const chat = this.getCurrentChat();
        this.selected_messages.forEach(item => {
            if (chat != null) {
                objs.push(chat.peer._chunks._findMessageById(item));
            }
        })

        return objs;
    }

    get selected_messages_count() {
        return this.selected_messages.length;
    }

    async showAttachment(event, msg, attachment) {
        event.preventDefault();

        const idinarray = msg.getAttachments().indexOf(attachment);
        const type = attachment.type;

        CMessageBox.toggleLoader(true);

        const queue_items = [];

        msg.getAttachments().forEach(att => {
            if (att[type]) {
                queue_items.push(att[type]);
            }
        });
        let viewer = null;
        const ids = idForItem(attachment[type]);
        const first = queue_items.find(function (p) {
            return idForItem(p) === ids;
        });

        if (!first) {
            imLog("IM | Messenger | Opening photo | Not found ", attachment, " image in", photos);
            return;
        };

        switch (type) {
            case "photo":
                if (typeof PhotoViewer === 'undefined') return;

                viewer = new PhotoViewer();
                viewer.context.type = "messenger";
                await viewer.loadAlbumContext({
                    count: queue_items.length,
                    items: queue_items
                });
                viewer.open();
                //viewer.setMode("tg");
                viewer.afterOpen(idForItem(first));

                break;
            case "video":
                viewer = new VideoViewer();
                viewer.context.not_load_comments = true;
                await viewer.loadCustomContext({
                    count: queue_items.length,
                    items: queue_items
                });
                viewer.open();
                // JUST ACCEPT IT
                //viewer.afterOpen(idForItem(first));
                viewer.afterOpen(first.id);

                break;
            case "audio":
                AudioViewer.openById(event, null, attachment.audio);
                break;
            default:
                console.error("I can't open it: ", attachment, msg, e);
        }

        CMessageBox.toggleLoader(false);
    }

    removeReply(render = true) {
        this.replyTo = null;

        if (render == true) {
            this.getWindow().update();
        }
    }
    removeForward(render = true) {
        this.forwarded_msg = null;
        if (render == true) {
            this.getWindow().update();
        }
    }

    _clearAttachments() {
        try {
            this.getWindow().container.querySelector(".post-horizontal").innerHTML = "";
            this.getWindow().container.querySelector(".post-vertical").innerHTML = "";
        } catch (e) {
            console.error(e);
        }
    }

    async _ensureAtEndBeforeSend(convo = null) {
        const currentConv = convo || window.im?.state?.getCurrentConvo();
        if (!currentConv) return;
        const win = this.getWindow();

        const chunks = currentConv.peer?._chunks;
        const scrollPos = currentConv.getScrollPosition();
        const endSp = currentConv.getEndScrollPosition();

        let isViewingHistory = false;

        if (currentConv._scroll != null && endSp != null && currentConv._scroll !== endSp) {
            isViewingHistory = true;
        }
        if (scrollPos && scrollPos.reachedNewestPosition === false) {
            isViewingHistory = true;
        }

        if (chunks) {
            const latestChunkMsg = chunks.getLatestMessage ? chunks.getLatestMessage() : null;
            const convLastMsg = currentConv.last_message || currentConv._last_message || currentConv._conversation?.last_message;

            const latestId = Number(latestChunkMsg?.id || latestChunkMsg?.data?.conversation_message_id || latestChunkMsg?.data?.id || 0);
            const convLastId = Number(convLastMsg?.id || convLastMsg?.data?.conversation_message_id || convLastMsg?.data?.id || 0);

            if (latestId > 0 && convLastId > 0 && latestId < convLastId) {
                isViewingHistory = true;
            }
        }

        if (isViewingHistory) {
            if (chunks) {
                chunks.chunks = [];
                chunks._map = new Map();
                chunks._messagesInited = false;
                chunks._cachedMessages = undefined;
                chunks.invalidateCache = true;
            }
            if (endSp) {
                endSp.recenter(null);
                await endSp.loadOlder();
            }
            currentConv._scroll = endSp;
            currentConv._scroll?._invalidateCache?.();
        } else {
            if (endSp) {
                const allChunks = endSp.getChronologicalChunks();
                if (allChunks.length > 0) {
                    endSp.windowEndIndex = allChunks.length - 1;
                    endSp.windowStartIndex = Math.max(0, endSp.windowEndIndex - (endSp.constructor.MAX_RENDERED_CHUNKS || 10) + 1);
                    endSp.reachedNewestPosition = true;
                    endSp._invalidateCache();
                }
            }
            currentConv._scroll = endSp;
        }

        if (win) {
            await win.update();
            win._scrollToEnd(false);
            win._clearUnreadSpacing();
            win.updateMountainButton();
        }
    }

    // onSendMessageButtonClick
    async onSendMessage() {
        const _tmp_atts = collect_attachments(u('.messenger-app--input---messagebox'));
        const win = this.getWindow();
        const rawText = win ? (win.getCurrentText() || '') : '';
        const cleanText = rawText.replace(/[\s\u200b\ufeff\u00a0]/g, '');

        if (!cleanText && _tmp_atts.length === 0 && !this.isForwarded() && this.replyTo == null) return false;

        if (this.editMsg != null) {
            if (!cleanText && _tmp_atts.length === 0) return false;
            if (isMessageTooLong(rawText)) {
                fastError(tr("message_is_too_long"));
                return false;
            }
            const trimmedEdit = cleanText ? trimMessageText(rawText) : '';
            this.editMsg.edit(trimmedEdit, _tmp_atts);

            this.cancelEdit();
            return;
        }

        if (isMessageTooLong(rawText, getMaxMessageTotalLength())) {
            fastError(tr("message_is_too_long"));
            return false;
        }

        await this._ensureAtEndBeforeSend(window.im?.state?.getCurrentConvo());

        this.sendToCurrentCorresponder();

        this.currentDraft = "";
        if (win) {
            win.currentDraft = "";
            win.setCurrentText("");
        }
        if (window.im?.state?.getCurrentConvo()) {
            window.im.state.getCurrentConvo().clearDraft();
        }
        this._clearAttachments();
        this.removeReply();
        this.removeForwarded();
    }

    async sendSticker(stickerId, packId = null, stickerData = null) {
        const corresponder = window.im?.state?.getCurrentConvo();
        if (!corresponder || !corresponder.peer) return;

        await this._ensureAtEndBeforeSend(corresponder);

        const view = this.getWindow();
        const reply_to = this.replyTo;
        let reply_param = null;
        if (reply_to) { reply_param = reply_to; }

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

        const randomId = Math.floor(Math.random() * 2147483647);

        const msg = new ChatMessage({
            'from_id': window.im.state.getOperator().id,
            'peer_id': corresponder.id,
            'date': Math.round((new Date()).getTime() / 1000),
            'is_sending': true,
            'is_sticker': 1,
            'random_id': randomId,
            'attachments': [{
                type: 'sticker',
                sticker: stickerObj
            }]
        });
        if (typeof msg._guessSender === 'function') {
            msg._guessSender();
        }
        msg.setText("");

        this.removeReply();
        this.removeForwarded();

        return await corresponder.peer.sendMessage(msg, reply_param, ['sticker' + sId], null, () => {
            if (view && typeof view._scrollToEnd === 'function') {
                view._scrollToEnd();
            }
        });
    }

    cancelEdit(render = true) {
        window.im.messenger.editMsg = null;
        const win = this.getWindow();
        this._clearAttachments();

        imLog("prevDraft:", this.prevDraft);
        const restored = this.prevDraft ? this.prevDraft : "";
        if (win) {
            win.setCurrentText(restored);
            win.currentDraft = String(restored);
        }
        this.currentDraft = String(restored);
        this.prevDraft = null;

        if (render == true) {
            this.getWindow()?.update();
        }
        setTimeout(() => {
            this.getWindow()?.setInputSelectionToEnd?.();
        }, 50);
    }

    get replyTo() {
        return this._replyTo || null;
    }

    set replyTo(val) {
        if (val) {
            this._editMsg = null;
        }
        this._replyTo = val;
    }

    get editMsg() {
        return this._editMsg || null;
    }

    set editMsg(val) {
        if (val) {
            this._replyTo = null;
        }
        this._editMsg = val;
    }

    isEditing() {
        return this.editMsg != null;
    }

    isReplying() {
        return this.replyTo != null;
    }

    async goToMessage(msg, presetConvo = null, open_tab = true) {
        try {
            if (open_tab) {
                const tab = await window.im.openTabByName("messenger");
                if (tab) await tab.render();
            }
        } catch (e) { console.error(e); }

        await this.view.goToMessage(msg, presetConvo);
    }

    setForwarded(msgs) { this.forwarded_msg = msgs; }
    removeForwarded() { this.forwarded_msg = null; }
    isForwarded() { return this.forwarded_msg != null && this.forwarded_msg.length > 0 }
    async onConversationsClick(convo, isForward = false, page = null) {
        this.forwarded_msg = null;
        if (isForward) {
            const fwdList = page?.options?.forward;
            if (page) {
                page.options.forward = null;
                if (page.tab) page.tab.options.forward = null;
                page.update();
                if (!window.im?.state?.is_compact_mode_enabled && page.tab) {
                    page.tab.close();
                }
            }
            this.unselectAll();
            await this.selectConversation(convo, false, true, fwdList);
        } else {
            await this.selectConversation(convo, false);
        }
    }

    showDaySwitcher(date = null) {
        openCalendarModal({
            initialDate: date,
            peerId: this.getCurrentChat()?.peer?.id
        });
    }

    scrollToUnread() {
        const win = this.getWindow();
        if (win && typeof win.scrollToUnread === 'function') {
            win.scrollToUnread();
        }
    }
}

export class MessengerPage extends IMPage {
    static getPageId() { return "messenger"; }
    isVisibleWhenHidden() { return true; }
    shouldCloseOnExit() {
        if (window.im?.state?.is_compact_mode_enabled) return false;
        return window.im.messenger.opened_tabs.length == 0;
    }

    constructor() {
        super();
        this.MAX_SELECTED_MESSAGES = 100;

        this.appEl = null;
        this.messagesListBlock = null;

        this.is_showing_profile = false;
        this.is_loading = false;
        this.had_more_one_tab = false;
        this.is_switching = false;

        this.opened_tabs = [];
        this.current_chat = null;
        this.selected_messages = [];

        this.toggled_peer_obj = null;

        this._replyTo = null;
        this._editMsg = null;
        this._scrollTicking = false;
        this._readObserver = null;
        this._readTimer = null;
        this._pendingReadId = 0;
        this._hasBoundReadVisibility = false;
    }

    reset() {
        this.opened_tabs = [];
        this.current_chat = null;
        this.selected_messages = [];
        this._replyTo = null;
        this._editMsg = null;
        this.toggled_peer_obj = null;
        if (this._readObserver) {
            try { this._readObserver.disconnect(); } catch (e) {}
            this._readObserver = null;
        }
        if (this._readTimer) {
            clearTimeout(this._readTimer);
            this._readTimer = null;
        }
        this._pendingReadId = 0;
        this.currentDraft = '';
        this.messagesListBlock = null;
        if (this.container) {
            try {
                this.container.innerHTML = '';
            } catch (e) {}
        }
    }
    get replyTo() {
        return window.im?.messenger?.replyTo || this._replyTo || null;
    }
    set replyTo(val) {
        if (window.im?.messenger) {
            window.im.messenger.replyTo = val;
        }
        this._replyTo = val;
    }

    get editMsg() {
        return window.im?.messenger?.editMsg || this._editMsg || null;
    }
    set editMsg(val) {
        if (window.im?.messenger) {
            window.im.messenger.editMsg = val;
        }
        this._editMsg = val;
    }

    getCurrentChat() {
        return window.im?.messenger?.getCurrentChat?.() || this.current_chat;
    }
    showHook() {
        try {
            const v = window.im?.messenger?.getCurrentChat();
            if (!v) {
                return;
            }

            if (v.peer && !v.peer._firstUnreadMsgId && (Number(v.unread_count || v._conversation?.unread_count || 0) > 0 || (typeof v.isRead === 'function' && !v.isRead()))) {
                const sp = v.getScrollPosition();
                const dayChunks = sp?.getDayDividedMessages?.() || [];
                for (const chunk of dayChunks) {
                    for (const msg of chunk.messages) {
                        if (msg && !msg.isMine() && !msg.isRead()) {
                            v.peer._firstUnreadMsgId = msg.id || msg.conversation_message_id;
                            break;
                        }
                    }
                    if (v.peer._firstUnreadMsgId) break;
                }
            }

            if (v.peer && v.peer._firstUnreadMsgId) {
                this.scrollToUnread();
            } else if (this._wasAtEndBeforeBackground || (v.draft && v.draft.isAtEnd)) {
                this._clearUnreadSpacing();
                this._scrollToEnd(false);
                this._wasAtEndBeforeBackground = false;
            } else if (v.draft && (v.draft.scroll != null || v.draft.anchorMsgId != null)) {
                this._clearUnreadSpacing();
                v.draft.loadScroll(this);
            } else {
                this._clearUnreadSpacing();
                this._scrollToEnd();
            }
            this.updateMountainButton();
            this._setupReadObserver();
            this._setupResizeListener();
            setTimeout(() => {
                this._checkVisibleUnreadImmediate();
                this._checkAndFillUnderflow();
            }, 150);
        } catch (e) { console.error(e); }
    }
    isDisablesScroll() { return true; }
    updTitle() {
        try {
            const cur = window.im?.messenger?.getCurrentChat();
            if (cur && cur.peer) {
                window.im.header.setPageTitle(cur.peer.getName());
            }
        } catch (e) {
            console.error(e);
        }
    }
    updateHeader(header) {
        const cur = window.im?.messenger?.getCurrentChat();
        if (cur && cur.peer) {
            header?.changeByConvNumber?.(1);
        } else if (window.im?.conversations) {
            header?.changeByConvNumber?.(Number(window.im.conversations.total_convs || 0));
        } else {
            header?.changeByConvNumber?.(0);
        }
    }
    _triggerUpdate() {
        if (window.im?.conversations) {
            window.im.conversations.update();
        }
        return this.update();
    }
    updUrl() {
        const url = new URL(location.href);
        url.searchParams.delete("joinByTopic");
        const cur = window.im?.messenger?.getCurrentChat();
        if (cur && cur.peer && cur.peer.id) {
            url.searchParams.set("sel", String(cur.peer.id));
        } else {
            url.searchParams.delete("sel");
        }
        window.im.state._pushState(url.toString());
    }

    //async render(container, special_mode = null, messages = null) {
    async render(container, options = {}, messenger = null) {
        const orig_messenger = messenger || window.im.messenger;
        try {
            const currentText = this.getCurrentText();
            orig_messenger.currentDraft = currentText || "";
            this.currentDraft = currentText || "";
        } catch (e) {
            console.error(e);
        }
        this.getNode().addClass("page-other");

        let messages = null;
        let special_mode = "";
        const root = container;
        if (!root) {
            console.error("no root")
            return;
        };

        const convTab = window.im?.tabs?.find(t => t.getPageId() === "conversations");
        const isForwarding = Boolean(convTab?.options?.forward && convTab.options.forward.length > 0);

        if (isForwarding) {
            render(html`<${ErrorConversation} isForward=${true} />`, root);
            return;
        }

        const currentConv = orig_messenger.getCurrentChat();
        if (!currentConv) {
            render(html`<${ErrorConversation} isForward=${false} />`, root);
            return;
        }

        const peer = currentConv ? currentConv.peer : null;
        const display_peer = this.toggled_peer_obj ? this.toggled_peer_obj : peer;
        const sp = currentConv.getScrollPosition();
        if (!messages && peer.isMessagesInited()) {
            messages = sp.getDayDividedMessages();
        }

        imLog("Messenger rendered messages:", messages);
        const is_rendering_contact_window = (window.im.tab == "contact" && special_mode === null);
        const initialDate = this.currentVisibleDate || (
            (messages && messages.length > 0)
                ? (messages[messages.length - 1].readable_date || messages[messages.length - 1].date || "")
                : ""
        );

        render(html`
        <div id="chat-page">
            <div class="chat-window ${peer.id == window.im.state.getId() ? "saved-msgs" : ""}">
            <${PeerTabsView} hadTab=${true} tabs=${orig_messenger.opened_tabs} currentChat=${orig_messenger.currentChatId} page=${this} convo=${currentConv} />
            <${PeerInfoView} page=${this} convo=${currentConv} togglePeerInfo=${() => { this.togglePeerInfo() }} />
            <${ActionsBar}
                selectedMessages=${orig_messenger.selected_messages_objs}
                count=${orig_messenger.selected_messages_count}
                onDelete=${() => this.callDeletion()}
                onUnselect=${() => orig_messenger.unselectAll()}
                onReply=${() => this.onReplyButtonClick()}
                onForwardClick=${() => { this.onForwardClick() }}
                onViewers=${(msg) => { this.onViewersButtonClick(null, msg || orig_messenger.selected_messages_objs[0]) }}
                onReport=${(msg) => { this.onReportButtonClick(null, msg || orig_messenger.selected_messages_objs[0]) }}
            />
            <div class="messenger-app messenger-layer">
                ${initialDate ? html`
                    <div class="im_floating_date_wrap" onClick=${(e) => this.onFloatingDateClick(e)}>
                        <b id="im_floating_date_text">${initialDate}</b>
                    </div>
                ` : ""}
                <${MessageListView}
                convo=${currentConv}
                dayDividedChunks=${messages} 
                page=${this} />
                ${!options.removeInput ? html`<${InputArea}
                convo=${currentConv}
                editMsg=${orig_messenger.editMsg}
                replyTo=${orig_messenger.replyTo}
                onRemoveReply=${() => orig_messenger.removeReply()}
                onSend=${() => orig_messenger.onSendMessage()}
                onKeyPress=${(e) => this.onTextareaKeyPress(e)}
                currentDraft=${orig_messenger.currentDraft}
                onInput=${(e) => {
                    const val = e.target.value !== undefined ? e.target.value : (e.target._contentEditable ? e.target._contentEditable.getText() : e.target.innerText);
                    this.currentDraft = val;
                    if (orig_messenger) orig_messenger.currentDraft = val;
                    this.checkMentionTrigger(e.target);
                }}
                togglePeerInfo=${(e) => { this.togglePeerInfo() }}
                clickOnReply=${(msg, e) => { this.clickOnReply(msg, e) }}
                forwarded_msg=${orig_messenger.forwarded_msg}
                onRemoveForward=${() => orig_messenger.removeForward()}
                mentionActive=${orig_messenger.mentionActive}
                mentionMatches=${orig_messenger.mentionMatches}
                mentionSelectedIndex=${orig_messenger.mentionSelectedIndex}
                onApplyMention=${(item) => this.applyMention(item)}
                />` : ""}
            </div>
            </div>
        </div>
        `, root);
        this._updPadding();
        this._setupReadObserver();
    }

    _updPadding() {
        // Obsolete with flex layout; no-op preserved for backwards compatibility
    }

    _getChronologicalMessages(currentConv) {
        if (!currentConv) return [];

        const allMsgs = [];
        const seen = new Set();

        const addMsg = (m) => {
            if (!m) return;
            const key = m.id != null ? m.id : (m.data?.random_id || m.data?.conversation_message_id);
            if (key != null && seen.has(key)) return;
            if (key != null) seen.add(key);
            allMsgs.push(m);
        };

        if (currentConv.peer && currentConv.peer._chunks) {
            const chunks = currentConv.peer._chunks.chunks || [];
            chunks.forEach(chunk => {
                if (chunk && chunk.messages) {
                    chunk.getMessages().forEach(addMsg);
                }
            });
        }

        if (typeof currentConv.getScrollPosition === 'function' && currentConv.getScrollPosition()) {
            const sp = currentConv.getScrollPosition();
            const days = sp._cachedDays || (typeof sp.getDayDividedMessages === 'function' ? sp.getDayDividedMessages() : []);
            (days || []).forEach(day => {
                if (day && day.messages) {
                    day.messages.forEach(addMsg);
                }
            });
        }

        if (currentConv.last_message) addMsg(currentConv.last_message);
        if (currentConv._last_message) addMsg(currentConv._last_message);

        const domNodes = this.container?.querySelectorAll('.messenger-app--messages---message[data-msg-id]');
        if (domNodes && domNodes.length > 0 && currentConv.peer?._chunks?._findMessageById) {
            domNodes.forEach(node => {
                const id = Number(node.getAttribute('data-msg-id'));
                if (id && !seen.has(id)) {
                    const m = currentConv.peer._chunks._findMessageById(id);
                    if (m) addMsg(m);
                }
            });
        }

        allMsgs.sort((a, b) => {
            const dateA = Number(a.data?.date || 0);
            const dateB = Number(b.data?.date || 0);
            if (dateA !== dateB) return dateA - dateB;
            const idA = Number(a.id || a.data?.conversation_message_id || 0);
            const idB = Number(b.id || b.data?.conversation_message_id || 0);
            return idA - idB;
        });

        return allMsgs;
    }

    getMentionCandidates(query) {
        const currentConv = window.im.messenger.getCurrentChat();
        if (!currentConv || !currentConv.peer) return [];

        const peer = currentConv.peer;
        const isChat = peer.supposed_type === "chat";
        const candidates = [];
        const q = (query || "").toLowerCase();
        const currentUid = Number(window.openvk ? window.openvk.current_id : window.im?.state?.getId());

        if (isChat) {
            const canMass = peer.can ? (peer.can("use_mass_mentions") || peer.can("mass_mentions")) : true;
            if (canMass) {
                const allLabel = tr("chat_mention_all");
                if (!q || "all".startsWith(q) || allLabel.toLowerCase().includes(q) || "все".startsWith(q) || "всем".startsWith(q)) {
                    candidates.push({
                        id: 0,
                        name: allLabel,
                        type: "all",
                        tag: "@all",
                        avatar: null
                    });
                }

                const onlineLabel = tr("chat_mention_online");
                if (!q || "online".startsWith(q) || onlineLabel.toLowerCase().includes(q) || "онлайн".startsWith(q)) {
                    candidates.push({
                        id: -1,
                        name: onlineLabel,
                        type: "online",
                        tag: "@online",
                        avatar: null
                    });
                }
            }

            let rawMembers = [];
            if (peer.members && Array.isArray(peer.members.items) && peer.members.items.length > 0) {
                rawMembers = peer.members.items;
            } else if (Array.isArray(peer.members) && peer.members.length > 0) {
                rawMembers = peer.members;
            } else if (peer.data && Array.isArray(peer.data.members) && peer.data.members.length > 0) {
                rawMembers = peer.data.members;
            } else if (peer.data?.chat_settings && Array.isArray(peer.data.chat_settings.active_ids) && peer.data.chat_settings.active_ids.length > 0) {
                rawMembers = peer.data.chat_settings.active_ids;
            } else if (peer.data && Array.isArray(peer.data.users) && peer.data.users.length > 0) {
                rawMembers = peer.data.users;
            }

            if (rawMembers.length === 0 && typeof peer.checkMembers === 'function' && (!peer.members || !peer.members.items || peer.members.items.length === 0)) {
                peer.checkMembers().then(() => {
                    const msgr = window.im?.messenger;
                    if (msgr && msgr.mentionActive) {
                        const c = msgr.getMentionCandidates(msgr.mentionQuery);
                        if (c.length > 0) {
                            msgr.mentionMatches = c;
                            msgr.update();
                        }
                    }
                }).catch(console.error);
            }

            const seenUids = new Set();
            for (const m of rawMembers) {
                let uid = 0;
                let prof = null;
                let mFirstName = "";
                let mLastName = "";
                let mPhoto = "";

                if (typeof m === "number" || typeof m === "string") {
                    uid = Number(m);
                } else if (m) {
                    uid = Number(m.member_id || m.id || m.user_id || 0);
                    if (m.profile) prof = m.profile;
                    if (m.first_name) mFirstName = m.first_name;
                    if (m.last_name) mLastName = m.last_name;
                    if (m.photo_50 || m.photo_100 || m.photo) mPhoto = m.photo_50 || m.photo_100 || m.photo;
                }

                if (!uid || uid === currentUid || seenUids.has(uid)) continue;
                seenUids.add(uid);

                let cachedProf = window.im?.cached_profiles?._findCachedProfileByIdEvenIfNotCached?.(uid)
                    || window.im?.cached_profiles?._findCachedProfileById?.(uid);

                let name = "";
                let firstName = "";
                let avatar = "";

                if (cachedProf && typeof cachedProf.getName === "function") {
                    name = cachedProf.getName();
                    firstName = cachedProf.first_name || (cachedProf.data && cachedProf.data.first_name) || name.split(" ")[0] || name;
                    avatar = cachedProf.getAvatar ? cachedProf.getAvatar("min", false) : (cachedProf.data?.photo_50 || cachedProf.data?.photo_100);
                } else if (prof) {
                    name = `${prof.first_name || ''} ${prof.last_name || ''}`.trim() || `id${uid}`;
                    firstName = prof.first_name || name.split(" ")[0] || name;
                    avatar = prof.photo_50 || prof.photo_100 || (prof.getAvatar ? prof.getAvatar("min", false) : null);
                } else if (mFirstName) {
                    name = `${mFirstName} ${mLastName}`.trim();
                    firstName = mFirstName;
                    avatar = mPhoto;
                } else {
                    name = `id${uid}`;
                    firstName = `id${uid}`;
                }

                let screenName = prof?.screen_name || prof?.domain || cachedProf?.screen_name || cachedProf?.domain;
                if (!screenName && cachedProf?.data) {
                    screenName = cachedProf.data.screen_name || cachedProf.data.domain;
                }
                if (!screenName && m) {
                    screenName = m.screen_name || m.domain;
                }

                let slug = (screenName && screenName !== `id${uid}` && screenName !== `club${Math.abs(uid)}`)
                    ? screenName
                    : (uid > 0 ? `id${uid}` : `club${Math.abs(uid)}`);
                let displaySlug = slug.startsWith('@') ? slug : `@${slug}`;

                if (!avatar || avatar.includes("camera_c.gif")) {
                    avatar = "/assets/packages/static/openvk/img/camera_50.png";
                }

                const matchQuery = !q ||
                    name.toLowerCase().includes(q) ||
                    firstName.toLowerCase().includes(q) ||
                    slug.toLowerCase().includes(q) ||
                    displaySlug.toLowerCase().includes(q) ||
                    String(uid).includes(q) ||
                    ("id" + uid).includes(q);

                if (matchQuery) {
                    candidates.push({
                        id: uid,
                        name: name,
                        firstName: firstName,
                        slug: slug,
                        displaySlug: displaySlug,
                        type: "user",
                        tag: `[id${uid}|${firstName}]`,
                        avatar: avatar
                    });
                }
            }
        } else {
            if (peer.id > 0) {
                const uid = Number(peer.id);
                if (uid !== currentUid) {
                    const name = peer.getName ? peer.getName() : (peer.name || `id${uid}`);
                    const firstName = peer.first_name || (peer.data && peer.data.first_name) || name.split(" ")[0] || name;
                    let avatar = peer.getAvatar ? peer.getAvatar("min", false) : (peer.data?.photo_50 || "/assets/packages/static/openvk/img/camera_50.png");
                    if (!avatar || avatar.includes("camera_c.gif")) {
                        avatar = "/assets/packages/static/openvk/img/camera_50.png";
                    }

                    const screenName = peer.screen_name || peer.domain || peer.data?.screen_name || peer.data?.domain;
                    const slug = (screenName && screenName !== `id${uid}`) ? screenName : `id${uid}`;
                    const displaySlug = slug.startsWith('@') ? slug : `@${slug}`;

                    const matchQuery = !q ||
                        name.toLowerCase().includes(q) ||
                        firstName.toLowerCase().includes(q) ||
                        slug.toLowerCase().includes(q) ||
                        displaySlug.toLowerCase().includes(q) ||
                        String(uid).includes(q) ||
                        ("id" + uid).includes(q);

                    if (matchQuery) {
                        candidates.push({
                            id: uid,
                            name: name,
                            firstName: firstName,
                            slug: slug,
                            displaySlug: displaySlug,
                            type: "user",
                            tag: `[id${uid}|${firstName}]`,
                            avatar: avatar
                        });
                    }
                }
            }
        }

        return candidates;
    }

    checkMentionTrigger(el) {
        if (!el) return;
        let text = "";
        let cursorPos = 0;

        if (el.tagName && el.tagName.toLowerCase() === "textarea") {
            text = el.value || "";
            cursorPos = el.selectionEnd != null ? el.selectionEnd : (el.selectionStart || 0);
        } else if (typeof el.getText === "function") {
            text = el.getText() || "";
            cursorPos = el.selectionEnd != null ? el.selectionEnd : (el.selectionStart != null ? el.selectionStart : text.length);
        } else if (el._contentEditable) {
            text = el._contentEditable.getText() || "";
            cursorPos = el.selectionEnd != null ? el.selectionEnd : (el._contentEditable.el?.selectionEnd || text.length);
        } else {
            text = el.innerText || el.textContent || "";
            cursorPos = text.length;
        }

        const textBefore = text.substring(0, cursorPos);
        const match = textBefore.match(/(?:^|[\s(])([@*])([^\s@*]*)$/);

        if (match) {
            const symbol = match[1];
            const symbolIdx = textBefore.length - match[2].length - 1;
            const query = match[2];
            const candidates = this.getMentionCandidates(query);
            if (candidates.length > 0) {
                const messenger = window.im?.messenger;
                if (messenger) {
                    messenger.mentionMatches = candidates;
                    messenger.mentionSelectedIndex = candidates.length - 1; // листаемый снизу вверх
                    messenger.mentionActive = true;
                    messenger.mentionQuery = query;
                    messenger.mentionTrigger = {
                        symbol: symbol,
                        symbolIdx: symbolIdx,
                        cursorPos: cursorPos,
                        query: query,
                    };
                }
                this.update();
                return;
            }
        }

        this.closeMention();
    }

    closeMention() {
        const messenger = window.im?.messenger;
        if (messenger && messenger.mentionActive) {
            messenger.mentionActive = false;
            messenger.mentionMatches = [];
            messenger.mentionSelectedIndex = 0;
            messenger.mentionQuery = "";
            messenger.mentionTrigger = null;
            this.update();
        }
    }

    applyMention(item) {
        if (!item) return;

        const el = this.container?.querySelector(".messenger-app--input---messagebox .content-editable, .messenger-app--input---messagebox textarea, #write .content-editable, #write textarea")
            || document.querySelector(".messenger-app--input---messagebox .content-editable, .messenger-app--input---messagebox textarea, #write .content-editable, #write textarea");
        if (!el) return;

        let text = "";
        let cursorPos = 0;
        const isTextarea = el.tagName && el.tagName.toLowerCase() === "textarea";

        if (isTextarea) {
            text = el.value || "";
            cursorPos = el.selectionEnd != null ? el.selectionEnd : (el.selectionStart || 0);
        } else if (typeof el.getText === "function") {
            text = el.getText() || "";
            cursorPos = el.selectionEnd != null ? el.selectionEnd : text.length;
        } else if (el._contentEditable) {
            text = el._contentEditable.getText() || "";
            cursorPos = el.selectionEnd != null ? el.selectionEnd : text.length;
        } else {
            text = el.innerText || el.textContent || "";
            cursorPos = text.length;
        }

        const messenger = window.im?.messenger;
        const trigger = messenger?.mentionTrigger;

        let symbolIdx = -1;
        let replaceEnd = cursorPos;

        const textBefore = text.substring(0, cursorPos);
        const match = textBefore.match(/(?:^|[\s(])([@*])([^\s@*]*)$/);

        if (match) {
            symbolIdx = textBefore.length - match[2].length - 1;
            replaceEnd = cursorPos;
        } else if (trigger && trigger.symbolIdx >= 0 && trigger.symbolIdx < text.length) {
            symbolIdx = trigger.symbolIdx;
            replaceEnd = Math.max(trigger.cursorPos, symbolIdx + (trigger.query ? trigger.query.length + 1 : 1));
        } else {
            const lastAt = text.lastIndexOf("@");
            const lastStar = text.lastIndexOf("*");
            symbolIdx = Math.max(lastAt, lastStar);
            if (symbolIdx >= 0) {
                replaceEnd = text.length;
            }
        }

        if (symbolIdx >= 0 && symbolIdx <= text.length) {
            const before = text.substring(0, symbolIdx);
            const after = text.substring(replaceEnd);
            const tagStr = item.tag || (item.type === 'all' ? '@all' : (item.type === 'online' ? '@online' : `[id${item.id}|${item.firstName || item.name}]`));
            const replacement = tagStr + " ";
            const newText = before + replacement + after;
            const newCursorPos = before.length + replacement.length;

            if (isTextarea) {
                el.value = newText;
                if (typeof el.setSelectionRange === "function") {
                    el.setSelectionRange(newCursorPos, newCursorPos);
                }
                el.focus();
            } else if (typeof el.setText === "function") {
                el.setText(newText);
                if (typeof el.editableFocus === "function") {
                    el.editableFocus(null, true);
                } else if (el._contentEditable && typeof el._contentEditable.editableFocus === "function") {
                    el._contentEditable.editableFocus(null, true);
                }
                el.focus();
            } else if (el._contentEditable) {
                el._contentEditable.setText(newText);
                if (typeof el._contentEditable.editableFocus === "function") {
                    el._contentEditable.editableFocus(null, true);
                }
                el.focus();
            } else {
                el.innerText = newText;
                el.focus();
            }

            this.currentDraft = newText;
            if (messenger) {
                messenger.currentDraft = newText;
            }
        }

        this.closeMention();
        this.update();
    }

    onTextareaKeyPress(e) {
        const ta = e.target;
        const isCtrl = e.ctrlKey || e.metaKey;

        const messenger = window.im?.messenger;
        if (messenger && messenger.mentionActive && messenger.mentionMatches && messenger.mentionMatches.length > 0) {
            if (e.key === "ArrowUp" || e.which === 38) {
                e.preventDefault();
                messenger.mentionSelectedIndex = (messenger.mentionSelectedIndex - 1 + messenger.mentionMatches.length) % messenger.mentionMatches.length;
                this.update();
                return false;
            }
            if (e.key === "ArrowDown" || e.which === 40) {
                e.preventDefault();
                messenger.mentionSelectedIndex = (messenger.mentionSelectedIndex + 1) % messenger.mentionMatches.length;
                this.update();
                return false;
            }
            if (e.key === "Enter" || e.which === 13 || e.key === "Tab" || e.which === 9) {
                e.preventDefault();
                const selected = messenger.mentionMatches[messenger.mentionSelectedIndex];
                if (selected) {
                    this.applyMention(selected);
                }
                return false;
            }
            if (e.key === "Escape" || e.which === 27) {
                e.preventDefault();
                this.closeMention();
                return false;
            }
        }

        if (e.which === 38 || e.key === "ArrowUp") {
            const currentConv = window.im.messenger.getCurrentChat();

            // Ctrl + ArrowUp: циклический переход по ответам (реплаям) в истории
            if (isCtrl) {
                if (window.im.messenger.isEditing()) {
                    return false;
                }
                if (currentConv) {
                    const allMsgs = this._getChronologicalMessages(currentConv);
                    const replyable = allMsgs.filter(m => m && !m.isDeleted() && !m.isAction() && (typeof m.can !== 'function' || m.can("reply")));

                    if (replyable.length > 0) {
                        e.preventDefault();
                        let targetMsg = null;
                        const currentReply = window.im.messenger.replyTo;

                        if (!currentReply) {
                            targetMsg = replyable[replyable.length - 1];
                        } else {
                            const currentId = currentReply.id;
                            const curIdx = replyable.findIndex(m =>
                                (currentId != null && m.id != null && m.id === currentId) || m === currentReply
                            );

                            if (curIdx > 0) {
                                targetMsg = replyable[curIdx - 1];
                            } else if (curIdx === 0) {
                                targetMsg = replyable[0];
                            } else {
                                targetMsg = replyable[replyable.length - 1];
                            }
                        }

                        if (targetMsg) {
                            const val = this.getCurrentText();
                            if (val) {
                                window.im.messenger.currentDraft = val;
                                this.currentDraft = val;
                            }
                            window.im.messenger.unselectAll();
                            window.im.messenger.replyTo = targetMsg;
                            this.update();
                            setTimeout(() => {
                                const targetEl = this.container?.querySelector(`.messenger-app--messages---message[data-msg-id="${targetMsg.id}"]`);
                                if (targetEl) {
                                    targetEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                                }
                                this.setInputSelectionToEnd();
                            }, 30);
                            return false;
                        }
                    }
                }
                return false;
            }

            // ArrowUp: редактирование последнего сообщения
            const isEmpty = this.isInputEmpty(ta);
            if (isEmpty && !window.im.messenger.isEditing() && window.im.messenger.replyTo == null) {
                if (currentConv) {
                    const allMsgs = this._getChronologicalMessages(currentConv);

                    let lastMyMsg = null;
                    for (let i = allMsgs.length - 1; i >= 0; i--) {
                        const m = allMsgs[i];
                        if (m && !m.isDeleted() && !m.isAction() && m.isMine() && m.can("edit")) {
                            lastMyMsg = m;
                            break;
                        }
                    }

                    if (lastMyMsg) {
                        e.preventDefault();
                        this.onEditButtonClick(e, lastMyMsg);
                        setTimeout(() => {
                            this.setInputSelectionToEnd();
                        }, 50);
                        return false;
                    }
                }
            }
        }

        // Ctrl + ArrowDown: переход вперед по реплаям или снятие реплая
        if ((e.which === 40 || e.key === "ArrowDown") && isCtrl) {
            if (window.im.messenger.isEditing()) {
                return false;
            }
            if (window.im.messenger.replyTo != null) {
                e.preventDefault();
                const currentConv = window.im.messenger.getCurrentChat();
                if (currentConv) {
                    const allMsgs = this._getChronologicalMessages(currentConv);
                    const replyable = allMsgs.filter(m => m && !m.isDeleted() && !m.isAction() && (typeof m.can !== 'function' || m.can("reply")));
                    const currentId = window.im.messenger.replyTo.id;
                    const curIdx = replyable.findIndex(m =>
                        (currentId != null && m.id != null && m.id === currentId) || m === window.im.messenger.replyTo
                    );

                    let nextReplyMsg = null;
                    if (curIdx >= 0 && curIdx < replyable.length - 1) {
                        nextReplyMsg = replyable[curIdx + 1];
                        window.im.messenger.replyTo = nextReplyMsg;
                        this.update();
                    } else {
                        window.im.messenger.removeReply();
                    }
                    setTimeout(() => {
                        if (nextReplyMsg) {
                            const targetEl = this.container?.querySelector(`.messenger-app--messages---message[data-msg-id="${nextReplyMsg.id}"]`);
                            if (targetEl) {
                                targetEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                            }
                        }
                        this.setInputSelectionToEnd();
                    }, 30);
                }
                return false;
            }
        }

        if (e.which === 27 || e.key === "Escape") {
            if (window.im.messenger.isEditing()) {
                e.preventDefault();
                window.im.messenger.cancelEdit();
                return false;
            }
            if (window.im.messenger.replyTo != null) {
                e.preventDefault();
                window.im.messenger.removeReply();
                return false;
            }
        }

        if (e.which !== 13) {
            const now = Date.now();
            const lastTyping = window.im.messenger._typingStarted;
            if (!lastTyping || now - lastTyping > 5000) {
                window.im.messenger._typingStarted = now;
                window.im.messenger.setWriting();
            }
        }

        if (e.which === 13 || e.key === "Enter") {
            window.im.messenger._typingStarted = null;
            if (!e.metaKey && !e.shiftKey) {
                e.preventDefault();
                ta.blur();
                window.im.messenger.onSendMessage();
                ta.focus();
                return false;
            }
        }
        this._updPadding();
        return true;
    }

    onMessageClick(msg, e) {
        if (msg.isDeleted()) {
            return;
        }

        if (msg.isError()) {
            const cmsg = new CMessageBox({
                title: tr("error"),
                body: tr("error_sending_msg") + ": <br>" + escapeHtml(msg.data.error_text),
                buttons: [tr("msg_resend"), tr("delete"), tr("msg_error_send_to_dev"), tr("cancel")],
                callbacks: [
                    () => {
                        msg.tryToResend();
                    },
                    () => {
                        msg.setDeleted(true);
                        const curChat = window.im?.messenger?.getCurrentChat();
                        if (curChat?.peer?._chunks) {
                            curChat.peer._chunks._invalidateCache();
                        }
                        if (typeof curChat?.getScrollPosition === 'function' && curChat.getScrollPosition()) {
                            curChat.getScrollPosition()._invalidateCache();
                        }
                        this._triggerUpdate();
                    },
                    async () => {
                        await window.im.messenger.selectConversationByPeerId(window.openvk.dev_id);
                        window.im.messenger.view.setCurrentText(msg.data.error_text);
                    },
                    () => { }
                ]
            });
            return;
        }

        if (e.button !== undefined && e.button !== 0) return;
        if (window.im?.messenger?.replyTo != null) return;

        // Skip interactive elements
        if (e.target.closest('a, button, input, textarea, ._avatar, .actions-2, .msg-dropdown-wrap, .msg-dropdown-btn, .msg-dropdown-menu, .audioEmbed, .play-button, .compact_video, .reply-msg-container, .star-icon, .delete-icon, .reply-icon, .edit-icon, .msg-restore-btn, .time')) {
            return;
        }

        // If the user selected text with mouse or double-clicked, don't toggle message selection
        const selection = window.getSelection();
        if (selection && selection.toString().trim().length > 0) {
            return;
        }
        if (e.detail > 1) {
            return;
        }

        this.toggleMessageSelection(msg, e);
    }

    async goToMessage(msg, presetConvo) {
        const id = Number(typeof msg === 'object' ? (msg.id || msg.data?.id) : msg);
        if (!id) return;

        const peerId = Number(
            (typeof msg === 'object' ? (msg.peer_id || msg.data?.peer_id) : null) ||
            presetConvo?.peer?.id ||
            presetConvo?.id ||
            window.im.messenger.currentChatId
        );

        let conv = presetConvo;
        if (!conv || (conv.peer && Number(conv.peer.id) !== peerId)) {
            try {
                conv = await window.im.conversations._findConvFromApi(peerId) || window.im.conversations._findConv(peerId);
            } catch (e) {
                console.error(e);
            }
        }
        if (!conv) return;

        if (Number(window.im.messenger.currentChatId) !== peerId) {
            window.im.messenger.setChat(conv);
            const tab = await window.im.openTabByName("messenger");
            if (tab) await tab.render();
        }

        const chunks = conv.peer._chunks;
        let targetMsg = (chunks && chunks._messagesInited) ? chunks._findMessageById(id) : null;
        let targetAnchorId = id;

        if (targetMsg) {
            // Сообщение уже есть в текущем диалоге — центрируем окно чанков вокруг него
            let sp = conv.getScrollPosition();
            if (!sp || !conv.hasScrollPosition()) {
                sp = new ScrollPosition(conv.peer);
                conv._scroll = sp;
            }
            sp.recenter(id);
            await this.update();
            this.scrollToMessage(id, peerId, conv);
            return;
        }

        // Сообщения нет в текущем диалоге — полный сброс всех чанков и загрузка через getHistory
        chunks.chunks = [];
        chunks._map = new Map();
        chunks._messagesInited = false;
        chunks._cachedMessages = undefined;
        chunks.invalidateCache = true;

        const centerChunk = new MessageChunk([], true, 41);
        centerChunk._direction = 'center';
        await centerChunk.fetch({
            peer_id: peerId,
            start_message_id: id,
            offset: -20,
            count: 41,
            extended: 1
        });

        // Проверяем, появилось ли желаемое сообщение после загрузки
        const foundInLoaded = centerChunk.messages && centerChunk.messages.find(m => Number(m.id) === id);
        if (foundInLoaded) {
            targetAnchorId = id;
        } else if (centerChunk.messages && centerChunk.messages.length > 0) {
            // Если желаемое сообщение не появилось — узнать какой ID под индексом 20 (или ближайший)
            const fallbackIdx = centerChunk.messages[20] ? 20 : Math.floor(centerChunk.messages.length / 2);
            const nearestMsg = centerChunk.messages[fallbackIdx] || centerChunk.messages[0];
            if (nearestMsg && nearestMsg.id) {
                targetAnchorId = Number(nearestMsg.id);
            }
        }

        chunks.appendChunk(centerChunk, true);
        chunks._messagesInited = true;

        const sp = new ScrollPosition(conv.peer);
        sp.relyMessageId = targetAnchorId;
        sp.direction = "any";
        conv._scroll = sp;
        sp._invalidateCache();

        await this.update();
        this.scrollToMessage(targetAnchorId, peerId, conv);
    }

    clickOnReply(msg, e) {
        this.goToMessage(msg);
    }

    onReplyButtonClick(e = null, msg = null) {
        if (e && e.stopPropagation) { e.stopPropagation(); }
        if (window.im.messenger.isForwarded()) { return; }

        const f = () => {
            let m = msg;
            if (!m) {
                const ids = window.im.messenger.selected_messages;
                const current_chat = window.im.messenger.getCurrentChat();
                m = (ids && ids.length > 0 && current_chat?.peer?._chunks) ? current_chat.peer._chunks._findMessageById(ids[0]) : null;
            }
            if (!m) { return; }

            window.im.messenger.unselectAll();
            window.im.messenger.replyTo = m;

            this.update();
            setTimeout(() => {
                this.setInputSelectionToEnd();
            }, 50);
        };

        if (window.im.messenger.editMsg != null) {
            this._triggerCancelEditingDialog(() => { f() });
        } else {
            f();
        }
    }

    onForwardClick() {
        const forwards = [];
        window.im.messenger.selected_messages_objs.forEach(item => {
            forwards.push(item);
        });

        if (window.im?.state?.is_compact_mode_enabled) {
            const convTab = window.im.tabs?.find(t => t.getPageId() === "conversations");
            if (convTab) {
                convTab.options = Object.assign({}, convTab.options, { forward: forwards });
                if (convTab.render_class) {
                    convTab.render_class.options = Object.assign({}, convTab.render_class.options, { forward: forwards });
                    convTab.render_class.update();
                }
                this.update();
                return;
            }
        }

        window.im.openTabByName("conversations", false, {
            "forward": forwards
        });
        //window.im.messenger.unselectAll();
    }

    onEditButtonClick(e, msg) {
        if (!msg || window.im.messenger.isForwarded()) { return; }
        if (typeof msg.can === 'function' && !msg.can("edit")) { return; }
        if (typeof msg.isSpecial === 'function' && (msg.isSpecial("sticker") || msg.isSpecial("gift"))) { return; }

        if (window.im.messenger.replyTo != null) {
            window.im.messenger.removeReply(false);
        }

        window.im.messenger.editMsg = msg;
        const msgText = msg.getText ? msg.getText(true) : (msg.data?.text || "");
        if (msgText.length > 0) {
            window.im.messenger.prevDraft = this.getCurrentText();
            window.im.messenger.currentDraft = msgText;
            this.setCurrentText(msgText);
        }

        if (msg.getAttachments().length > 0) {
            unpack_attachments_into_node(u(this.container.querySelector("#write")), msg.getAttachments());
        }

        this.update();
        setTimeout(() => {
            this.setInputSelectionToEnd();
        }, 50);
    }

    async onViewersButtonClick(e, msg) {
        if (e && e.stopPropagation) e.stopPropagation();
        if (window.im.messenger.isForwarded()) { return; }

        const peerId = msg.data?.peer_id || msg.peer?.id;
        const cmid = msg.data?.conversation_message_id || msg.conversation_message_id || msg.data?.local_id || msg.local_id || msg.data?.id;

        const cmsg = new CMessageBox({
            title: tr("message_viewers_title"),
            body: `<div class="message-viewers-modal-loader"><div id="gif_loader"></div></div>`,
            buttons: [tr("close")],
            callbacks: [() => { }]
        });

        try {
            const res = await window.OVKAPI.call("messages.getMessageViewers", {
                peer_id: peerId,
                conversation_message_id: cmid,
                message_id: msg.data?.id || cmid,
                extended: 1
            });

            const profiles = res.profiles || [];
            const items = res.items || [];

            if (!profiles.length && !items.length) {
                cmsg.getNode().find(".message-viewers-modal-loader").parent().html(`
                    <div class="message-viewers-empty">
                        ${tr("message_viewers_empty")}
                    </div>
                `);
                return;
            }

            const profMap = new Map();
            profiles.forEach(p => profMap.set(p.id, p));

            const usersListHtml = items.map(it => {
                const prof = profMap.get(it.user_id) || {
                    id: it.user_id,
                    first_name: "id" + it.user_id,
                    last_name: "",
                    photo_50: "/assets/packages/static/openvk/img/camera_50.png"
                };
                const fullName = escapeHtml(`${prof.first_name || ""} ${prof.last_name || ""}`.trim());
                const ava = prof.photo_50 || prof.photo_100 || "/assets/packages/static/openvk/img/camera_50.png";
                const isOnline = prof.online == 1;

                return `
                    <div class="message-viewer-row">
                        <a href="/id${prof.id}" target="_blank" class="message-viewer-ava-link">
                            <img src="${ava}" class="message-viewer-ava" />
                        </a>
                        <div class="message-viewer-info">
                            <a href="/id${prof.id}" target="_blank" class="message-viewer-name">
                                ${fullName}
                            </a>
                            <span class="message-viewer-time">
                                ${isOnline ? tr('online') : tr('offline')}
                            </span>
                        </div>
                    </div>
                `;
            }).join("");

            const isMobile = window.im?.state?.is_mobile;

            const titleCount = tr("message_viewers_count", items.length);
            cmsg.getNode().find(".message-viewers-modal-loader").parent().html(`
                <div class="message-viewers-list-wrap">
                    <div class="message-viewers-header">
                        ${titleCount}
                    </div>
                    <div class="message-viewers-list ${isMobile ? "mobile" : ""}">
                        ${usersListHtml}
                    </div>
                </div>
            `);
        } catch (err) {
            cmsg.getNode().find(".message-viewers-modal-loader").parent().html(`
                <div class="message-viewers-error">
                    ${tr("error")}: ${escapeHtml(err?.message || "Failed to load viewers")}
                </div>
            `);
        }
    }

    async onRestoreMessageClick(msg, e) {
        if (e && e.stopPropagation) e.stopPropagation();
        if (!msg || !msg.id) return;
        if (typeof msg.can === 'function' ? !msg.can('restore') : !msg.isMine()) return;

        try {
            const peerId = msg.data?.peer_id || msg.peer?.id || window.im?.messenger?.getCurrentChat()?.peer?.id;
            const res = await window.OVKAPI.call("messages.restore", {
                message_id: msg.id,
                peer_id: peerId
            });

            if (res === 1 || res) {
                if (msg.data._orig_text !== undefined) {
                    msg.restore();
                } else {
                    try {
                        const fetched = await window.OVKAPI.call("messages.getById", {
                            message_ids: msg.id,
                            peer_id: peerId
                        });
                        if (fetched && fetched.items && fetched.items[0]) {
                            const fMsg = fetched.items[0];
                            msg.restore(fMsg.text, fMsg.attachments);
                        } else {
                            msg.restore();
                        }
                    } catch (e2) {
                        msg.restore();
                    }
                }

                const curChat = window.im?.messenger?.getCurrentChat ? window.im.messenger.getCurrentChat() : null;
                if (curChat?.peer?._chunks) {
                    curChat.peer._chunks._invalidateCache();
                }
                this.update();
            }
        } catch (err) {
            console.error("Failed to restore message:", err);
        }
    }

    onPinButtonClick(e, msg) {
        if (window.im.messenger.isForwarded()) { return; }
        const isPinned = msg.isPinned();
        const cmsg = new CMessageBox({
            title: tr("confirm"),
            body: isPinned == true ? tr("unpin_button_click") : tr("pin_button_click"),
            buttons: [tr("yes"), tr("no")],
            callbacks: [async () => {
                if (isPinned == true) {
                    await msg.togglePin(false);
                } else {
                    await msg.togglePin(true);
                }

                this._triggerUpdate();
            }, () => { }]
        })
    }

    onTimeClick(event, msg) {
        if (window.im.messenger.isForwarded()) { return; }
        if (window.im.state.is_debug) {
            const cmsg = new CMessageBox({
                title: "...",
                body: `<textarea></textarea>`,
                buttons: [tr("close")],
                callbacks: [() => { }],
            });
            const p = Object.assign({}, msg.data);
            p.sender = null;
            cmsg.getNode().find("textarea").last().value = JSON.stringify(p, "", 4);
        }
    }

    onReportButtonClick(e, msg) {
        if (window.im.messenger.isForwarded()) { return; }
        let is_sending = false;
        const cmsg = new CMessageBox({
            title: tr("report_question"),
            close_on_buttons: false,
            body: `
            <p>${tr("going_to_report_message")}</p>
            <textarea id='uReportMsgInput' placeholder='${tr("reason")}'></textarea>
            `,
            buttons: [tr("confirm_m"), tr("close")],
            callbacks: [async () => {
                if (is_sending) {
                    return;
                }

                is_sending = true;
                const text = cmsg.getNode().find("#uReportMsgInput").last().value;

                const res = await window.OVKAPI.call("messages.report", {
                    "comment": text,
                    "peer_id": msg.data.peer_id,
                    "message_id": msg.data.conversation_message_id,
                    "group_id": window.im.state.getId() > 0 ? null : Math.abs(window.im.state.getId()),
                }, true);

                if (!res.error_msg) {
                    MessageBox(tr("action_successfully"), tr("will_be_watched"), ["OK"], [Function.noop]);

                    cmsg.close();
                } else {
                    fastError(res.error_msg);
                }
            }, () => {
                cmsg.close();
            }],
        });
    }

    _triggerCancelEditingDialog(callback = null) {
        const cmsg = new CMessageBox({
            title: tr("confirm"),
            body: tr("cancel_edit_confirmation"),
            buttons: [tr("yes"), tr("no")],
            callbacks: [() => {
                this.cancelEdit();

                if (callback) {
                    callback();
                }
            }, () => { }]
        })
    }

    toggleMessageSelection(msg, e) {
        if (msg.isDeleted()) { return; }
        if (window.im.messenger.isForwarded()) { return; }
        if (msg.id == null) {
            if (e.target.closest(".error-checkmark") == null) {
                const c = new CMessageBox({
                    title: tr("confirm"),
                    body: tr("cancel_sending_confirmation"),
                    buttons: [tr("yes"), tr("no")],
                    callbacks: [() => {
                        msg.setDeleted();
                        this._triggerUpdate();
                    }, () => { }]
                });
            }
        }

        if (window.im.messenger.isEditing()) {
            this._triggerCancelEditingDialog();
            return;
        }

        if (!window.im.messenger.isMessageSelected(msg)) {
            window.im.messenger.selectMessage(msg);
        } else {
            window.im.messenger.unselectMessage(msg);
        }
        this.update();
    }

    async togglePeerInfo(sender = null) {
        console.log(sender)
        if (window.im.messenger.is_switching == true) {
            return;
        }

        window.im.messenger.is_switching = true;

        if (window.im.getSelectedTabId() == "contact") {
            //window.im.selectTab('messenger');
            //window.im.messenger.toggled_peer_obj = null;
            const contactTab = window.im.getTab("contact");
            if (contactTab) {
                contactTab.close();
            }
            window.im.openTabByName('messenger');
        } else {
            const _c = window.im.state.getCurrentConvo();
            if (_c?.peer && !_c.peer.isILeft()) {
                await _c.peer.checkMembers();
            }

            if (typeof window.im !== 'undefined' && window.im.selectTab) {
                window.im.openTabByName('contact', false, {
                    peer: {
                        "peer": sender
                    }
                });
            }
        }

        window.im.messenger.is_switching = false;
    }

    onAuthorNameClick(e, msg) {
        e.preventDefault();
        e.stopPropagation();

        this.togglePeerInfo(msg.sender);
    }

    getMessagesContainer() {
        if (this._messagesContainer && document.body.contains(this._messagesContainer)) {
            return this._messagesContainer;
        }
        this._messagesContainer = this.container ? this.container.querySelector(".messenger-app--messages") : document.querySelector(".messenger-app--messages");
        return this._messagesContainer;
    }

    getScrollTop() {
        const el = this.getMessagesContainer();
        return el ? el.scrollTop : 0;
    }

    getScrollHeight() {
        const el = this.getMessagesContainer();
        return el ? el.scrollHeight : 0;
    }

    getFirstVisibleMessageElement() {
        const container = this.getMessagesContainer();
        if (!container) return null;
        const msgs = container.querySelectorAll('.messenger-app--messages---message[data-msg-id]');
        const len = msgs.length;
        if (len === 0) return null;

        const containerRect = container.getBoundingClientRect();
        const targetTop = containerRect.top + 20;

        let low = 0;
        let high = len - 1;
        let best = null;

        while (low <= high) {
            const mid = (low + high) >> 1;
            const rect = msgs[mid].getBoundingClientRect();
            if (rect.bottom > targetTop) {
                best = msgs[mid];
                high = mid - 1;
            } else {
                low = mid + 1;
            }
        }

        return best || msgs[len - 1];
    }

    async _performScrollPreservingUpdate(actionFn) {
        const container = this.getMessagesContainer();
        if (!container) {
            if (typeof actionFn === "function") await actionFn();
            return;
        }

        const anchorMsg = this.getFirstVisibleMessageElement();
        const anchorId = anchorMsg ? (anchorMsg.getAttribute('data-msg-id') || anchorMsg.dataset?.msgId) : null;
        const containerRectBefore = container.getBoundingClientRect();
        const anchorRectBefore = anchorMsg ? anchorMsg.getBoundingClientRect() : null;
        const anchorRelTopBefore = (anchorRectBefore && containerRectBefore)
            ? (anchorRectBefore.top - containerRectBefore.top)
            : null;
        const oldScrollTop = container.scrollTop;
        const oldScrollHeight = container.scrollHeight;

        if (typeof actionFn === "function") {
            await actionFn();
        }

        let currentAnchor = (anchorMsg && container.contains(anchorMsg)) ? anchorMsg : null;
        if (!currentAnchor && anchorId) {
            currentAnchor = container.querySelector(`.messenger-app--messages---message[data-msg-id="${anchorId}"]`);
        }

        if (currentAnchor && anchorRelTopBefore !== null) {
            const containerRectAfter = container.getBoundingClientRect();
            const anchorRectAfter = currentAnchor.getBoundingClientRect();
            const anchorRelTopAfter = anchorRectAfter.top - containerRectAfter.top;
            const diff = anchorRelTopAfter - anchorRelTopBefore;
            if (Math.abs(diff) > 0.5) {
                container.scrollTop = oldScrollTop + diff;
            }
        } else {
            const diff = container.scrollHeight - oldScrollHeight;
            if (Math.abs(diff) > 0.5) {
                container.scrollTop = oldScrollTop + diff;
            }
        }
    }

    onMessagesScroll(e = null) {
        if (this._scrollTicking) return;
        this._scrollTicking = true;
        window.requestAnimationFrame(() => {
            this._scrollTicking = false;
            this._handleMessagesScroll(e);
        });
    }

    onMessagesWheel(e) {
        if (!e || e.ctrlKey || e.metaKey || e.altKey) return;
        if (e.deltaY < 0) {
            const container = this.getMessagesContainer();
            if (!container || this.is_loading) return;

            const currentConvo = this.getCurrentChat();
            const scrollPos = currentConvo?.getScrollPosition();
            if (!scrollPos || scrollPos.reachedOldestPosition) return;

            const arrayEl = container.querySelector(".messenger-app--messages-array");
            const isUnderflowing = arrayEl && (arrayEl.offsetHeight < container.clientHeight);

            if (container.scrollTop <= 100 || isUnderflowing) {
                if (isUnderflowing) {
                    this._checkAndFillUnderflow();
                } else {
                    this.onMessagesScroll();
                }
            }
        }
    }

    onMessagesTouchStart(e) {
        if (e && e.touches && e.touches[0]) {
            this._touchStartY = e.touches[0].clientY;
        }
    }

    onMessagesTouchMove(e) {
        if (!e || !e.touches || !e.touches[0] || this._touchStartY == null) return;
        const currentY = e.touches[0].clientY;
        const deltaY = currentY - this._touchStartY;
        if (deltaY > 30) {
            const container = this.getMessagesContainer();
            if (!container || this.is_loading) return;

            const currentConvo = this.getCurrentChat();
            const scrollPos = currentConvo?.getScrollPosition();
            if (!scrollPos || scrollPos.reachedOldestPosition) return;

            const arrayEl = container.querySelector(".messenger-app--messages-array");
            const isUnderflowing = arrayEl && (arrayEl.offsetHeight < container.clientHeight);

            if (container.scrollTop <= 10 || isUnderflowing) {
                if (isUnderflowing) {
                    this._checkAndFillUnderflow();
                } else {
                    this.onMessagesScroll();
                }
            }
        }
    }

    _setupResizeListener() {
        if (typeof window !== "undefined" && !this._hasBoundResize) {
            this._hasBoundResize = true;
            window.addEventListener("resize", () => {
                if (this._resizeTimer) clearTimeout(this._resizeTimer);
                this._resizeTimer = setTimeout(() => {
                    this._checkAndFillUnderflow();
                }, 100);
            });
            this._setupVisibilityListener();
        }
    }

    onTabFocusOrVisible() {
        const isVisible = typeof document === 'undefined' || !document.hidden;
        if (isVisible) {
            const currentConvo = this.getCurrentChat();
            if (currentConvo) {
                const hasUnread = Number(currentConvo.unread_count || currentConvo._conversation?.unread_count || 0) > 0 || (typeof currentConvo.isRead === 'function' && !currentConvo.isRead());
                if (hasUnread && !currentConvo.peer?._firstUnreadMsgId) {
                    const sp = currentConvo.getScrollPosition();
                    const dayChunks = sp?.getDayDividedMessages?.() || [];
                    for (const chunk of dayChunks) {
                        for (const msg of chunk.messages) {
                            if (msg && !msg.isMine() && !msg.isRead()) {
                                currentConvo.peer._firstUnreadMsgId = msg.id || msg.conversation_message_id;
                                break;
                            }
                        }
                        if (currentConvo.peer?._firstUnreadMsgId) break;
                    }
                }

                if (currentConvo.peer?._firstUnreadMsgId) {
                    this.scrollToUnread();
                } else if (this._wasAtEndBeforeBackground || (typeof this.isAtEnd === 'function' && this.isAtEnd(150))) {
                    this._scrollToEnd(false);
                }
                this._wasAtEndBeforeBackground = false;
                this._setupReadObserver();
                this._checkVisibleUnreadImmediate();
                if (this._pendingReadId > 0 || this._pendingReadCmid > 0) {
                    this._scheduleMarkAsRead(this._pendingReadId, this._pendingReadCmid);
                }
            }
        }
    }

    _setupVisibilityListener() {
        if (typeof window !== "undefined" && !this._hasBoundVisibility) {
            this._hasBoundVisibility = true;
            const onVisibilityChange = () => {
                setTimeout(() => {
                    this.onTabFocusOrVisible();
                }, 50);
            };
            if (window.im?.state?.on) {
                window.im.state.on('visibility_change', ({ is_visible }) => {
                    if (is_visible) onVisibilityChange();
                });
            }
            window.addEventListener("im:visibility_change", (e) => {
                if (e.detail?.is_visible) onVisibilityChange();
            });
            document.addEventListener("visibilitychange", onVisibilityChange);
            window.addEventListener("focus", onVisibilityChange);
        }
    }

    async _checkAndFillUnderflow() {
        const container = this.getMessagesContainer();
        if (!container || this.is_loading) return;

        const currentConvo = this.getCurrentChat();
        const scrollPos = currentConvo?.getScrollPosition();
        if (!scrollPos || scrollPos.reachedOldestPosition) return;

        const currentPeerId = currentConvo?.peer?.id;
        const arrayEl = container.querySelector(".messenger-app--messages-array");
        if (!arrayEl) return;

        const arrayHeight = arrayEl.offsetHeight;
        const viewportH = container.clientHeight;

        if (viewportH > 0 && arrayHeight > 0 && arrayHeight < viewportH && !scrollPos.reachedOldestPosition) {
            this.is_loading = true;
            const topLoader = container.querySelector(".im_top_loader") || document.querySelector(".im_top_loader");
            if (topLoader) topLoader.style.display = "block";
            let hasError = false;
            let loadedAny = false;
            const prevMsgCount = container.querySelectorAll(".messenger-app--messages---message[data-msg-id]").length;

            try {
                await scrollPos.loadOlder();
                if (this.getCurrentChat()?.peer?.id !== currentPeerId) {
                    return;
                }
                if (topLoader) topLoader.style.display = "none";
                await this._performScrollPreservingUpdate(async () => {
                    await scrollPos.result();
                });

                if (this.getCurrentChat()?.peer?.id !== currentPeerId) {
                    return;
                }

                const newMsgCount = container.querySelectorAll(".messenger-app--messages---message[data-msg-id]").length;
                if (newMsgCount > prevMsgCount) {
                    loadedAny = true;
                }
            } catch (err) {
                hasError = true;
                console.error("IM | _checkAndFillUnderflow error:", err);
            } finally {
                this.is_loading = false;
                if (topLoader) topLoader.style.display = "none";
                this.updateMountainButton();

                if (!hasError && loadedAny && !scrollPos.reachedOldestPosition && this.getCurrentChat()?.peer?.id === currentPeerId) {
                    setTimeout(() => this._checkAndFillUnderflow(), 50);
                }
            }
        }
    }

    async _handleMessagesScroll(e = null) {
        if (this.is_loading) return;
        const currentConvo = this.getCurrentChat();
        if (!currentConvo) return;
        const scrollPos = currentConvo.getScrollPosition();
        if (!scrollPos) return;

        const container = this.getMessagesContainer();
        if (!container) return;

        const _scroll = container.scrollTop;
        const scrollHeight = container.scrollHeight;
        const viewportH = container.clientHeight;
        const scrollBottom = Math.max(0, scrollHeight - _scroll - viewportH);

        const visibleAnchor = this.getFirstVisibleMessageElement();
        if (visibleAnchor) {
            const dayContainer = visibleAnchor.closest('.messenger-app--messages-day');
            const dayDivider = dayContainer ? dayContainer.querySelector('.messenger-app--messages-day-time b') : null;
            const dayText = dayDivider ? dayDivider.textContent.trim() : '';
            if (dayText) {
                this.currentVisibleDate = dayText;
                const floatDateWrap = this.container?.querySelector('.im_floating_date_wrap') || document.querySelector('.im_floating_date_wrap');
                const floatDateEl = this.container?.querySelector('#im_floating_date_text') || document.querySelector('#im_floating_date_text');
                if (floatDateEl && floatDateEl.textContent !== dayText) {
                    floatDateEl.textContent = dayText;
                }

                if (floatDateWrap && dayDivider) {
                    const containerRect = container.getBoundingClientRect();
                    const dividerRect = dayDivider.getBoundingClientRect();
                    const isDividerAtTop = (dividerRect.top >= containerRect.top - 12 && dividerRect.bottom <= containerRect.top + 50);
                    if (isDividerAtTop) {
                        floatDateWrap.style.opacity = '0';
                        floatDateWrap.style.pointerEvents = 'none';
                    } else {
                        floatDateWrap.style.opacity = '1';
                        floatDateWrap.style.pointerEvents = 'auto';
                    }
                }
            }
        }

        const topThreshold = 200;
        const bottomThreshold = 200;

        if (_scroll < topThreshold && !scrollPos.reachedOldestPosition) {
            this.is_loading = true;
            const topLoader = container.querySelector(".im_top_loader") || document.querySelector(".im_top_loader");
            if (topLoader) topLoader.style.display = "block";
            const currentPeerId = currentConvo?.peer?.id;
            try {
                await scrollPos.loadOlder();
                if (this.getCurrentChat()?.peer?.id !== currentPeerId) return;
                if (topLoader) topLoader.style.display = "none";
                await this._performScrollPreservingUpdate(async () => {
                    await scrollPos.result();
                });
                if (this.getCurrentChat()?.peer?.id !== currentPeerId) return;
            } catch (err) {
                console.error("IM | loadOlder error:", err);
            } finally {
                this.is_loading = false;
                if (topLoader) topLoader.style.display = "none";
                this.onMessagesScroll();
            }
        } else if (scrollBottom < bottomThreshold && !scrollPos.reachedNewestPosition) {
            this.is_loading = true;
            const currentPeerId = currentConvo?.peer?.id;
            try {
                await scrollPos.loadNewer();
                if (this.getCurrentChat()?.peer?.id !== currentPeerId) return;
                await this._performScrollPreservingUpdate(async () => {
                    await scrollPos.result();
                });
                if (this.getCurrentChat()?.peer?.id !== currentPeerId) return;
                if (scrollPos.reachedNewestPosition) {
                    const currentChat = this.getCurrentChat();
                    if (currentChat) {
                        currentChat._scroll = currentChat.getEndScrollPosition();
                        if (currentChat.peer) {
                            currentChat.peer.read();
                        }
                    }
                }
            } catch (err) {
                console.error("IM | loadNewer error:", err);
            } finally {
                this.is_loading = false;
                this.onMessagesScroll();
            }
        }

        if (this.isAtEnd(60)) {
            const currentChat = this.getCurrentChat();
            if (currentChat && (currentChat.unread_count === 0 || currentChat.isRead())) {
                this._clearUnreadSpacing();
            }
        }

        this.updateMountainButton();
        this._checkVisibleUnreadImmediate();
    }

    callDeletion() {
        const ids = window.im.messenger.selected_messages;
        if (!ids || ids.length === 0) return;

        const gid = window.im.state.getId();
        const current_chat = window.im.messenger.getCurrentChat();
        if (!current_chat) return;

        const currentUserId = window.openvk ? window.openvk.current_id : window.im.state.getId();
        const isChatAdmin = Boolean(
            (current_chat.peer && typeof current_chat.peer.isAdmin === 'function' && current_chat.peer.isAdmin()) ||
            (current_chat._conversation && current_chat._conversation.chat_settings && current_chat._conversation.chat_settings.admin_id === currentUserId) ||
            (current_chat._conversation && current_chat._conversation.chat_settings && current_chat._conversation.chat_settings.is_admin) ||
            (current_chat._conversation && current_chat._conversation.admin_id === currentUserId) ||
            (current_chat.peer && current_chat.peer.data && current_chat.peer.data.admin_id === currentUserId)
        );

        let canDeleteForAll = ids.length > 0;
        if (!isChatAdmin) {
            ids.forEach((item) => {
                const m = current_chat.peer._chunks._findMessageById(item);
                if (m) {
                    const fromId = m.data ? m.data.from_id : (m.from_id || 0);
                    if (fromId != currentUserId) {
                        canDeleteForAll = false;
                    }
                } else {
                    canDeleteForAll = false;
                }
            });
        }

        const performDelete = async (deleteForAll = false) => {
            let ids2 = [];
            ids.forEach((item) => {
                let m = current_chat.peer._chunks._findMessageById(item);
                ids2.push(item);
                if (m) {
                    m.setDeleted(true);
                }
            });

            const params = {
                "message_ids": ids2.join(","),
                "peer_id": current_chat.peer.id,
                "delete_for_all": deleteForAll ? 1 : 0,
            };
            if (gid < 0) {
                params["group_id"] = Math.abs(gid);
            }
            try {
                await window.OVKAPI.call("messages.delete", params);
            } catch (e) {
                console.error(e);
            }
            if (current_chat.peer && current_chat.peer._chunks) {
                current_chat.peer._chunks._invalidateCache();
            }
            if (typeof current_chat.getScrollPosition === 'function' && current_chat.getScrollPosition()) {
                current_chat.getScrollPosition()._invalidateCache();
            }
            this._triggerUpdate();
            window.im.messenger.unselectAll();
        };

        const buttons = [tr("delete_for_me")];
        const callbacks = [() => performDelete(false)];

        if (canDeleteForAll) {
            buttons.push(tr("delete_for_all"));
            callbacks.push(() => performDelete(true));
        }

        buttons.push(tr("cancel"));
        callbacks.push(() => { });

        new CMessageBox({
            title: tr("message_deletion", ids.length),
            body: tr("message_deletion_confirm"),
            buttons: buttons,
            callbacks: callbacks,
        });
    }

    isAtEnd(threshold = 120) {
        const el = this.getMessagesContainer();
        if (!el || el.offsetParent === null) return false;
        const scrollBottom = Math.max(0, el.scrollHeight - el.scrollTop - el.clientHeight);
        return scrollBottom <= threshold;
    }

    getScroll() { return this.getScrollTop(); }

    _scrollTo(scroll_progress) {
        const el = this.getMessagesContainer();
        if (!el) return;
        if (scroll_progress === "end") {
            scroll_progress = el.scrollHeight;
        }

        imLog("scrolling messages container to: ", scroll_progress);
        el.scrollTop = scroll_progress;
    }

    onFloatingDateClick(e) {
        if (e) e.stopPropagation();
        if (window.im?.messenger?.showDaySwitcher) {
            window.im.messenger.showDaySwitcher(this.currentVisibleDate || null);
        } else if (typeof window.DaySwitcher !== "undefined") {
            new window.DaySwitcher(this.currentVisibleDate || null);
        }
    }

    _clearUnreadSpacing() {
        const el = this.getMessagesContainer();
        if (!el) return;
        el.classList.remove("has-unread-divider");
        const arrayEl = el.querySelector(".messenger-app--messages-array");
        if (arrayEl) {
            if (arrayEl.style.marginTop) arrayEl.style.marginTop = "";
            if (arrayEl.style.paddingBottom) arrayEl.style.paddingBottom = "";
        }
    }

    _scrollToEnd(smooth = false) {
        imLog("IM | scrolling messages to the end");
        this._clearUnreadSpacing();
        const el = this.getMessagesContainer();
        if (el) {
            if (smooth && typeof el.scrollTo === 'function') {
                el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
            } else {
                el.scrollTop = el.scrollHeight;
            }
            requestAnimationFrame(() => {
                if (el) el.scrollTop = el.scrollHeight;
            });
        }
    }

    updateMountainButton() {
        const container = this.getMessagesContainer();
        if (!container) return;

        const currentConv = this.getCurrentChat();
        const scrollPos = currentConv?.getScrollPosition();
        const chunks = currentConv?.peer?._chunks;

        let isViewingHistory = false;

        if (currentConv) {
            if (currentConv._scroll != null && currentConv._scroll !== currentConv.getEndScrollPosition()) {
                isViewingHistory = true;
            }
            if (scrollPos && scrollPos.reachedNewestPosition === false) {
                isViewingHistory = true;
            }

            const latestChunkMsg = chunks?.getLatestMessage ? chunks.getLatestMessage() : null;
            const convLastMsg = currentConv.last_message || currentConv._last_message || currentConv._conversation?.last_message;

            const latestId = Number(latestChunkMsg?.id || latestChunkMsg?.data?.conversation_message_id || 0);
            const convLastId = Number(convLastMsg?.id || convLastMsg?.data?.conversation_message_id || 0);

            if (latestId > 0 && convLastId > 0 && latestId < convLastId) {
                isViewingHistory = true;
            }
        }

        const scrollBottom = Math.max(0, container.scrollHeight - container.scrollTop - container.clientHeight);

        const shouldShow = isViewingHistory || (scrollBottom > 2000);

        const endNode = this.getNode().find(".messenger-app-end");
        if (shouldShow) {
            endNode.addClass("m-mountain");
        } else {
            endNode.removeClass("m-mountain");
        }
    }

    scrollToUnread() {
        let attempts = 0;
        const maxAttempts = 35;

        const tryScroll = () => {
            attempts++;
            const el = document.getElementById("im_unread_divider");
            const container = this.getMessagesContainer();
            const arrayEl = container ? container.querySelector(".messenger-app--messages-array") : null;

            if (el && container) {
                container.classList.add("has-unread-divider");

                const topTargetMargin = 12;
                const currentRelTop = el.getBoundingClientRect().top - container.getBoundingClientRect().top;
                const scrollDelta = currentRelTop - topTargetMargin;
                container.scrollTop += scrollDelta;

                this.updateMountainButton();

                if (attempts < 5) {
                    requestAnimationFrame(() => {
                        const newRelTop = el.getBoundingClientRect().top - container.getBoundingClientRect().top;
                        const maxScroll = container.scrollHeight - container.clientHeight;
                        if (Math.abs(newRelTop - topTargetMargin) > 2 && container.scrollTop < maxScroll) {
                            tryScroll();
                        } else {
                            this._setupReadObserver();
                        }
                    });
                } else {
                    this._setupReadObserver();
                }
                return true;
            }

            if (attempts < maxAttempts) {
                setTimeout(tryScroll, 35);
            } else {
                this._scrollToEnd();
                this._setupReadObserver();
            }
            return false;
        };

        requestAnimationFrame(() => {
            tryScroll();
        });
    }

    _isMessengerVisible() {
        if (!location.pathname.startsWith('/im')) return false;
        const container = this.getMessagesContainer();
        if (!container || !document.body.contains(container)) return false;
        if (container.offsetParent === null) return false;
        const pageEl = this.container || container.closest('.im_page');
        if (pageEl && pageEl.classList.contains('hidden')) return false;
        return true;
    }

    _setupReadObserver() {
        if (!this._isMessengerVisible()) return;
        if (this._readObserver) {
            this._readObserver.disconnect();
            this._readObserver = null;
        }

        const container = this.getMessagesContainer();
        if (!container || container.offsetParent === null || typeof IntersectionObserver === "undefined") return;

        const currentConv = this.getCurrentChat();
        const currentInRead = Number(currentConv?.peer?.in_read || currentConv?._conversation?.in_read || 0);
        const currentInReadCmid = Number(currentConv?.peer?.in_read_cmid || currentConv?._conversation?.in_read_cmid || 0);
        const lastMarkedCmid = Number(this._lastMarkedReadCmid || 0);
        const lastMarkedId = Number(this._lastMarkedReadId || 0);
        const alreadyReadCmidBorder = Math.max(currentInReadCmid, lastMarkedCmid);
        const alreadyReadIdBorder = Math.max(currentInRead, lastMarkedId);

        const unreadElements = container.querySelectorAll(".messenger-app--messages---message.unread[data-msg-id]");
        if (!unreadElements || unreadElements.length === 0) return;

        this._readObserver = new IntersectionObserver((entries) => {
            if (typeof document !== "undefined" && document.hidden) return;

            let maxVisibleUnreadId = 0;
            let maxVisibleUnreadCmid = 0;
            entries.forEach((entry) => {
                if (entry.isIntersecting && entry.intersectionRatio >= 0.1) {
                    const id = Number(entry.target.getAttribute("data-msg-id"));
                    const cmid = Number(entry.target.getAttribute("data-msg-cmid")) || 0;
                    if (id && id > maxVisibleUnreadId) {
                        maxVisibleUnreadId = id;
                    }
                    if (cmid && cmid > maxVisibleUnreadCmid) {
                        maxVisibleUnreadCmid = cmid;
                    }
                }
            });

            if (maxVisibleUnreadId > 0 || maxVisibleUnreadCmid > 0) {
                if ((maxVisibleUnreadCmid > 0 && maxVisibleUnreadCmid > alreadyReadCmidBorder) || (maxVisibleUnreadId > 0 && maxVisibleUnreadId > alreadyReadIdBorder)) {
                    this._scheduleMarkAsRead(maxVisibleUnreadId, maxVisibleUnreadCmid);
                }
            }
        }, {
            root: container,
            threshold: [0.1, 0.5]
        });

        unreadElements.forEach(el => {
            const id = Number(el.getAttribute("data-msg-id"));
            const cmid = Number(el.getAttribute("data-msg-cmid")) || 0;
            if ((cmid > 0 && cmid > alreadyReadCmidBorder) || (id > 0 && id > alreadyReadIdBorder)) {
                this._readObserver.observe(el);
            }
        });

        this._checkVisibleUnreadImmediate();
    }

    _checkVisibleUnreadImmediate() {
        if (!this._isMessengerVisible()) return;
        const container = this.getMessagesContainer();
        if (!container || container.offsetParent === null || (typeof document !== "undefined" && document.hidden)) return;

        const currentConv = this.getCurrentChat();
        const currentInRead = Number(currentConv?.peer?.in_read || currentConv?._conversation?.in_read || 0);
        const currentInReadCmid = Number(currentConv?.peer?.in_read_cmid || currentConv?._conversation?.in_read_cmid || 0);
        const lastMarkedCmid = Number(this._lastMarkedReadCmid || 0);
        const lastMarkedId = Number(this._lastMarkedReadId || 0);
        const alreadyReadCmidBorder = Math.max(currentInReadCmid, lastMarkedCmid);
        const alreadyReadIdBorder = Math.max(currentInRead, lastMarkedId);

        const containerRect = container.getBoundingClientRect();
        const unreadElements = container.querySelectorAll(".messenger-app--messages---message.unread[data-msg-id]");
        let maxId = 0;
        let maxCmid = 0;

        unreadElements.forEach(el => {
            const id = Number(el.getAttribute("data-msg-id"));
            const cmid = Number(el.getAttribute("data-msg-cmid")) || 0;
            if ((cmid > 0 && cmid > alreadyReadCmidBorder) || (id > 0 && id > alreadyReadIdBorder)) {
                const rect = el.getBoundingClientRect();
                const isVisible = (rect.bottom > containerRect.top && rect.top < containerRect.bottom);
                if (isVisible) {
                    if (id > maxId) maxId = id;
                    if (cmid > maxCmid) maxCmid = cmid;
                }
            }
        });

        if (maxId > 0 || maxCmid > 0) {
            this._scheduleMarkAsRead(maxId, maxCmid);
        }
    }

    _scheduleMarkAsRead(maxId, maxCmid = 0) {
        const currentChat = this.getCurrentChat();
        const currentInRead = Number(currentChat?.peer?.in_read || currentChat?._conversation?.in_read || 0);
        const currentInReadCmid = Number(currentChat?.peer?.in_read_cmid || currentChat?._conversation?.in_read_cmid || 0);
        const alreadyMarkedCmid = Number(this._lastMarkedReadCmid || 0);
        const alreadyMarkedId = Number(this._lastMarkedReadId || 0);

        const hasUnreadCmid = maxCmid > 0 && (maxCmid > currentInReadCmid || maxCmid > alreadyMarkedCmid);
        const hasUnreadId = maxId > 0 && (maxId > currentInRead || maxId > alreadyMarkedId);

        if (!hasUnreadCmid && !hasUnreadId) {
            return;
        }

        this._pendingReadId = Math.max(this._pendingReadId || 0, maxId || 0);
        this._pendingReadCmid = Math.max(this._pendingReadCmid || 0, maxCmid || 0);

        if (this._readTimer) {
            clearTimeout(this._readTimer);
        }

        this._readTimer = setTimeout(async () => {
            this._readTimer = null;
            if (typeof document !== "undefined" && document.hidden) {
                return;
            }

            const idToRead = this._pendingReadId;
            const cmidToRead = this._pendingReadCmid;
            this._pendingReadId = 0;
            this._pendingReadCmid = 0;

            if (idToRead > 0) {
                this._lastMarkedReadId = Math.max(this._lastMarkedReadId || 0, idToRead);
                if (currentChat?.peer) {
                    currentChat.peer.in_read = Math.max(currentChat.peer.in_read || 0, idToRead);
                }
                if (currentChat?._conversation) {
                    currentChat._conversation.in_read = Math.max(currentChat._conversation.in_read || 0, idToRead);
                }
            }
            if (cmidToRead > 0) {
                this._lastMarkedReadCmid = Math.max(this._lastMarkedReadCmid || 0, cmidToRead);
                if (currentChat?.peer) {
                    currentChat.peer.in_read_cmid = Math.max(currentChat.peer.in_read_cmid || 0, cmidToRead);
                }
                if (currentChat?._conversation) {
                    currentChat._conversation.in_read_cmid = Math.max(currentChat._conversation.in_read_cmid || 0, cmidToRead);
                }
            }

            if (currentChat && currentChat.peer && typeof currentChat.peer.read === "function") {
                await currentChat.peer.read(idToRead, cmidToRead);
            }
        }, 200);
    }

    async scrollToEndOfChat(event, convo = null) {
        if (event && typeof event.preventDefault === "function") {
            event.preventDefault();
            event.stopPropagation();
        }
        const currentConv = convo || this.getCurrentChat();
        if (!currentConv) return;

        if (currentConv.peer?._chunks) {
            currentConv.peer._chunks.chunks = [];
            currentConv.peer._chunks._map = new Map();
            currentConv.peer._chunks._messagesInited = false;
            currentConv.peer._chunks._cachedMessages = undefined;
            currentConv.peer._chunks.invalidateCache = true;
        }

        const endSp = currentConv.getEndScrollPosition();
        if (endSp) {
            endSp.recenter(null);
            await endSp.loadOlder();
        }
        currentConv._scroll = endSp;
        currentConv._scroll?._invalidateCache?.();

        await this.update();
        this._scrollToEnd(false);
        this._clearUnreadSpacing();

        this.updateMountainButton();

        if (currentConv.peer && typeof currentConv.peer.read === "function") {
            currentConv.peer.read();
        }

        setTimeout(() => this._checkAndFillUnderflow(), 100);
    }

    scrollToMessage(msgId, peerId = null, conv = null) {
        const targetId = Number(typeof msgId === 'object' ? (msgId.id || msgId.data?.id) : msgId);
        const pid = Number(
            peerId ||
            (typeof msgId === 'object' ? (msgId.peer_id || msgId.data?.peer_id) : null) ||
            window.im.messenger.currentChatId
        );

        let attempts = 0;
        const maxAttempts = 25;

        const tryScroll = () => {
            attempts++;
            let el = document.querySelector(`#msg${pid}-${targetId}`) || document.querySelector(`[data-msg-id="${targetId}"]`);

            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                el.classList.remove("animated");
                void el.offsetWidth;
                el.classList.add("animated");
                setTimeout(() => {
                    if (el && document.body.contains(el)) {
                        el.classList.remove("animated");
                    }
                }, 5000);
                this.updateMountainButton();
                imLog('IM | Scrolled to message anchor msg' + pid + '-' + targetId);
                return true;
            }

            if (attempts < maxAttempts) {
                setTimeout(tryScroll, 50);
            } else if (conv && typeof conv.getScrollPosition === 'function') {
                const visibleMsgs = (conv.getScrollPosition() ? conv.getScrollPosition().getMessages() : []) || [];
                if (visibleMsgs.length > 0) {
                    let closest = visibleMsgs[0];
                    let minDiff = Math.abs(Number(closest.id) - targetId);
                    for (const m of visibleMsgs) {
                        if (m && m.id) {
                            const diff = Math.abs(Number(m.id) - targetId);
                            if (diff < minDiff) {
                                minDiff = diff;
                                closest = m;
                            }
                        }
                    }
                    if (closest && closest.id) {
                        const fallbackEl = document.querySelector(`#msg${pid}-${closest.id}`) || document.querySelector(`[data-msg-id="${closest.id}"]`);
                        if (fallbackEl) {
                            fallbackEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            fallbackEl.classList.remove("animated");
                            void fallbackEl.offsetWidth;
                            fallbackEl.classList.add("animated");
                            setTimeout(() => {
                                if (fallbackEl && document.body.contains(fallbackEl)) {
                                    fallbackEl.classList.remove("animated");
                                }
                            }, 5000);
                        }
                    }
                }
            }
            return false;
        };

        requestAnimationFrame(() => {
            tryScroll();
        });
    }

    getCurrentText() {
        if (!this.container) return "";
        const el = this.container.querySelector(".messenger-app--input---messagebox .content-editable, .messenger-app--input---messagebox textarea");
        if (!el) return "";
        if (el.tagName && el.tagName.toLowerCase() === "textarea") {
            return el.value || "";
        }
        if (el._contentEditable && typeof el._contentEditable.getText === "function") {
            return el._contentEditable.getText();
        }
        if (typeof el.getText === "function") {
            return el.getText();
        }
        return el.innerText || el.textContent || "";
    }
    setCurrentText(text) {
        if (!this.container) return;
        const el = this.container.querySelector(".messenger-app--input---messagebox .content-editable, .messenger-app--input---messagebox textarea, #write .content-editable, #write textarea");
        if (!el) return;
        if (el.tagName && el.tagName.toLowerCase() === "textarea") {
            el.value = text;
        } else if (el._contentEditable && typeof el._contentEditable.setText === "function") {
            if (!text && typeof el._contentEditable.clear === "function") {
                el._contentEditable.clear();
            } else {
                el._contentEditable.setText(text);
            }
        } else if (typeof el.setText === "function") {
            el.setText(text);
        } else {
            el.innerText = text;
        }

        const writeEl = this.container.querySelector("#write");
        if (writeEl) {
            const ta = writeEl.querySelector("textarea");
            if (ta && ta !== el) ta.value = text;
        }

        if (!text) {
            this.currentDraft = "";
            if (window.im?.messenger) {
                window.im.messenger.currentDraft = "";
            }
            const curChat = this.getCurrentChat();
            if (curChat && typeof curChat.clearDraft === "function") {
                curChat.clearDraft();
            }
        }
    }
    isInputEmpty(el) {
        if (!el) el = this.container?.querySelector(".messenger-app--input---messagebox .content-editable, .messenger-app--input---messagebox textarea, #write .small-textarea");
        if (!el) return true;
        let text = "";
        if (el.tagName && el.tagName.toLowerCase() === "textarea") {
            text = el.value || "";
        } else if (el._contentEditable && typeof el._contentEditable.getText === "function") {
            text = el._contentEditable.getText();
        } else if (typeof el.getText === "function") {
            text = el.getText();
        } else if (el.value !== undefined) {
            text = el.value || "";
        } else {
            text = el.innerText || el.textContent || "";
        }
        return !text || text.trim().length === 0;
    }
    setInputSelectionToEnd(el) {
        if (!el) {
            el = this.container?.querySelector(".messenger-app--input---messagebox .content-editable, .messenger-app--input---messagebox textarea, #write .small-textarea");
        }
        if (!el) return;
        el.focus();
        if (el.tagName && el.tagName.toLowerCase() === "textarea") {
            const len = el.value ? el.value.length : 0;
            if (typeof el.setSelectionRange === "function") {
                el.setSelectionRange(len, len);
            }
        } else if (typeof el.setSelectionRange === "function") {
            el.setSelectionRange();
        } else if (window.getSelection && document.createRange) {
            try {
                const range = document.createRange();
                range.selectNodeContents(el);
                range.collapse(false);
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
            } catch (err) { }
        }
    }
    getCurrentAttachments() { return [this.container.querySelector(".post-horizontal").innerHTML, this.container.querySelector(".post-vertical").innerHTML]; }
}

export class ContactPage extends IMPage {
    shouldCloseOnExit() { return true; }
    static getPageId() { return "contact"; }

    async beforeRender(container) {
        this.addLoadSkeleton(container, true);
        const currentCorresponder = window.im.state.getCurrentConvo();
        if (currentCorresponder?.peer && !currentCorresponder.peer.isILeft()) {
            await currentCorresponder.peer.checkMembers();
        }
        this.removeLoadSkeleton(container);
    }

    async render(container) {
        this.getNode().addClass("page-other");

        const currentCorresponder = window.im.state.getCurrentConvo();
        let peer = this.options?.peer;
        if (peer && peer.peer) {
            peer = peer.peer;
        }
        if (!peer || typeof peer.hasAvatar !== 'function') {
            const peerId = (typeof peer === 'number' ? peer : peer?.id) || this.options?.peer_id;
            if (peerId) {
                peer = window.im.cached_profiles?._findProfile(peerId);
            }
            if (!peer) {
                peer = currentCorresponder?.peer || currentCorresponder;
            }
        }

        render(html`<${PeerWindow} fromConvo=${currentCorresponder} convo=${peer} />`, container);
    }
}

export class ChatTopicPreviewPage extends IMPage {
    shouldCloseOnExit() { return true; }
    static getPageId() { return "chat_preview_topic"; }

    async render(container) {
        const chat = this.options.topic;

        render(html`<${TopicConversationChat} chat_id=${chat} />`, container);
    }
}
