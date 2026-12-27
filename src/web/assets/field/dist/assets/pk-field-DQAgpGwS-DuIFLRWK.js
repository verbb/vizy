const __vite__mapDeps=(i,m=__vite__mapDeps,d=(m.f||(m.f=["./markdown-CD-93Boz.js","./rolldown-runtime-BLXQ4ufn.js"])))=>i.map(i=>d[i]);
import{C as e,S as t,_ as n,a,b,c,d,f,g,i,o,p,r,t as m,u,v,w}from"./class-map-Dm-WMI5q.js";import{i as _,o as h,t as y}from"./form-control.styles-CQ93gnVf-BL09gRvo.js";import{b as l}from"./dismissible-stack-BgV-2Tch-C9hPavmk.js";import{t as x}from"./unsafe-html-DOeavj-o.js";import{n as S}from"./preload-helper-Tajvzt7p.js";var C=(e,t)=>{let n=e._$AN;if(n===void 0)return!1;for(let e of n)e._$AO?.(t,!1),C(e,t);return!0},s=e=>{let t,n;do{if((t=e._$AM)===void 0)break;(n=t._$AN).delete(e),e=t}while(n?.size===0)},T=e=>{for(let t;t=e._$AM;e=t){let n=t._$AN;if(n===void 0)t._$AN=n=new Set;else if(n.has(e))break;n.add(e),O(t)}};function E(e){this._$AN===void 0?this._$AM=e:(s(this),this._$AM=e,T(this))}function D(e,t=!1,n=0){let a=this._$AH,b=this._$AN;if(b!==void 0&&b.size!==0){if(t){if(Array.isArray(a))for(let e=n;e<a.length;e++)C(a[e],!1),s(a[e]);else a!=null&&(C(a,!1),s(a))}else C(this,e)}}var O=e=>{e.type==o.CHILD&&(e._$AP??=D,e._$AQ??=E)},k=class extends a{constructor(){super(...arguments),this._$AN=void 0}_$AT(e,t,n){super._$AT(e,t,n),T(this),this.isConnected=e._$AU}_$AO(e,t=!0){e!==this.isConnected&&(this.isConnected=e,e?this.reconnected?.():this.disconnected?.()),t&&(C(this,e),s(this))}setValue(e){if(h(this._$Ct))this._$Ct._$AI(e,this);else{let t=[...this._$Ct._$AH];t[this._$Ci]=e,this._$Ct._$AI(t,this,0)}}disconnected(){}reconnected(){}},A=class{constructor(e){this.G=e}disconnect(){this.G=void 0}reconnect(e){this.G=e}deref(){return this.G}},j=class{constructor(){this.Y=void 0,this.Z=void 0}get(){return this.Y}pause(){this.Y??=new Promise(e=>this.Z=e)}resume(){this.Z?.(),this.Y=this.Z=void 0}},M=e=>!_(e)&&typeof e.then==`function`,N=0x3fffffff,P=i(class extends k{constructor(){super(...arguments),this._$Cwt=N,this._$Cbt=[],this._$CK=new A(this),this._$CX=new j}render(...e){return e.find(e=>!M(e))??n}update(e,t){let a=this._$Cbt,b=a.length;this._$Cbt=t;let c=this._$CK,d=this._$CX;this.isConnected||this.disconnected();for(let e=0;e<t.length&&!(e>this._$Cwt);e++){let n=t[e];if(!M(n))return this._$Cwt=e,n;e<b&&n===a[e]||(this._$Cwt=N,b=0,Promise.resolve(n).then(async e=>{for(;d.get();)await d.get();let t=c.deref();if(t!==void 0){let a=t._$Cbt.indexOf(n);a>-1&&a<t._$Cwt&&(t._$Cwt=a,t.setValue(e))}}))}return n}disconnected(){this._$CK.disconnect(),this._$CX.pause()}reconnected(){this._$CK.reconnect(this),this._$CX.resume()}}),F=b`
    @layer pk-component {
        .pk-inline-markdown a {
            color: var(--pk-color-blue-500);
            text-decoration: none;
        }

        .pk-inline-markdown a:hover {
            text-decoration: underline;
        }

        /* Craft p code — gray chip; tip/warning/error override bg/border on pk-field. */
        .pk-inline-markdown code {
            /* Craft --border-hairline ≈ gray-800 @ 10%. */
            border: 1px solid color-mix(in srgb, var(--pk-color-gray-800) 10%, transparent);
            border-radius: var(--pk-radius-sm);
            background: var(--pk-color-gray-100);
            padding-block: 0.0625em;
            padding-inline: 0.25em;
            font-family: var(--pk-font-family-mono, ui-monospace, monospace);
            /* v1 field help/errors used [&_code]:text-[0.85em] — tighter than --pk-font-size-mono (0.9em). */
            font-size: var(--pk-inline-markdown-code-font-size, 0.85em);
            line-height: var(--pk-line-height-mono, 1.5);
            /* Inherit tip/warning/error/instructions text color (Craft parity). */
            color: inherit;
        }
    }
`;function I({control:e,labelId:t,instructionsId:n,errorsId:a,warningId:b,tipId:c,controlId:d,hasLabel:f,hasInstructions:g,hasErrors:i,hasWarning:o,hasTip:p,hasRequired:r=!1,invalid:m=!1}){e.id||=d,f?e.setAttribute(`aria-labelledby`,t):e.removeAttribute(`aria-labelledby`);let u=[g?n:``,i?a:``,o?b:``,p?c:``].filter(Boolean);u.length>0?e.setAttribute(`aria-describedby`,u.join(` `)):e.removeAttribute(`aria-describedby`),r?e.setAttribute(`aria-required`,`true`):e.removeAttribute(`aria-required`);let v=!!(m||i);v?(e.setAttribute(`aria-invalid`,`true`),e.setAttribute(`aria-errormessage`,a)):(e.removeAttribute(`aria-invalid`),e.removeAttribute(`aria-errormessage`)),function(e,t){`invalid`in e?e.invalid=t:e.toggleAttribute(`invalid`,t)}(e,v)}var L,R,z=()=>R??=S(()=>import(`./markdown-CD-93Boz.js`).then(e=>()=>L=e.renderInlineMarkdown),__vite__mapDeps([0,1]),import.meta.url),B=e=>e?r(e):g;function V(e){return e?L?B(L(e)):P(z().then(t=>B(t(e))),e):g}var H=b`
    @layer pk-component {
        :host {
            display: block;
            width: 100%;
        }

        .form-control__control {
            display: block;
            position: relative;
            width: 100%;
        }

        .form-control__header--with-end {
            flex-direction: row;
            align-items: flex-start;
            justify-content: space-between;
            gap: 0.75rem;
        }

        .form-control__header-main {
            display: flex;
            flex-direction: column;
            gap: 0.125rem;
            min-width: 0;
            flex: 1 1 auto;
        }

        .form-control__header-end {
            flex-shrink: 0;
        }

        .form-control__required {
            display: inline-flex;
            align-items: center;
            color: var(--pk-color-rose-600);
            line-height: 0;
        }

        .form-control__required svg {
            display: block;
            width: 10px;
            height: 10px;
        }

        .form-control__translatable {
            display: inline-flex;
            align-items: center;
            color: var(--pk-color-gray-550);
            line-height: 0;
        }

        .form-control__translatable svg {
            display: block;
            width: 1rem;
            height: 1rem;
            fill: currentColor;
        }

        .form-control__errors {
            margin: 0;
            padding-inline-start: 20px;
            color: var(--pk-color-error);
            font-family: var(--pk-font-family);
            font-size: var(--pk-font-size-base);
            line-height: var(--pk-line-height);
            list-style: square;
        }

        .form-control__errors:empty {
            display: none;
        }

        .form-control__warning {
            display: flex;
            align-items: flex-start;
            gap: 0.25rem;
            min-width: 0;
            margin: 0;
            color: var(--pk-color-warning);
            font-family: var(--pk-font-family);
            font-size: var(--pk-font-size-base);
            line-height: var(--pk-line-height);
        }

        .form-control__warning:empty {
            display: none;
        }

        .form-control__warning-icon {
            display: inline-flex;
            flex-shrink: 0;
            margin-top: 0.3em;
            width: 0.75rem;
            height: 0.75rem;
            line-height: 0;
        }

        .form-control__warning-text {
            min-width: 0;
            margin: 0;
        }

        .form-control__warning-icon svg {
            display: block;
            width: 100%;
            height: 100%;
        }

        /* Craft .warning code — amber chip matching warning text. */
        .form-control__warning .pk-inline-markdown code {
            background-color: var(--pk-color-amber-100);
            border-color: var(--pk-color-amber-300);
        }

        .form-control__tip {
            display: flex;
            align-items: flex-start;
            gap: 0.25rem;
            min-width: 0;
            margin: 0;
            color: var(--pk-color-sky-700);
            font-family: var(--pk-font-family);
            font-size: var(--pk-font-size-base);
            line-height: var(--pk-line-height);
        }

        .form-control__tip:empty {
            display: none;
        }

        .form-control__tip-icon {
            display: inline-flex;
            flex-shrink: 0;
            margin-top: 0.3em;
            width: 0.75rem;
            height: 0.75rem;
            line-height: 0;
        }

        .form-control__tip-text {
            min-width: 0;
            margin: 0;
        }

        .form-control__tip-icon svg {
            display: block;
            width: 100%;
            height: 100%;
        }

        .form-control__tip-text a {
            text-decoration: underline;
        }

        /* Craft .tip code — sky/notice chip matching tip text. */
        .form-control__tip .pk-inline-markdown code {
            background-color: var(--pk-color-sky-100);
            border-color: var(--pk-color-sky-300);
        }

        /* Craft --bg-error / --border-error pattern for field errors. */
        .form-control__errors.pk-inline-markdown code {
            background-color: var(--pk-color-red-100);
            border-color: var(--pk-color-red-300);
        }
    }
`,U=class extends d{constructor(...e){super(...e),this.hasSlotController=new x(this,`label`,`instructions`,`hint`,`header-end`,`warning`,`tip`,`errors`),this.baseId=l(`pk-field`),this.label=``,this.instructions=``,this.required=!1,this.translatable=!1,this.warning=``,this.tip=``,this.errors=[],this.for=``,this.onLabelClick=e=>{let t=e.target;t instanceof Element&&(t.closest(`button, a, input, select, textarea, [role="button"], [role="link"]`)||this.focusControl())},this.onControlSlotChange=()=>{this.syncControlAria(),this.requestUpdate()}}static{this.styles=[y,F,H]}connectedCallback(){super.connectedCallback();let e=this.getAttribute(`hint`);e&&!this.instructions&&(this.instructions=e)}updated(e){super.updated(e),(e.has(`label`)||e.has(`instructions`)||e.has(`errors`)||e.has(`warning`)||e.has(`tip`)||e.has(`required`)||e.has(`for`))&&this.syncControlAria()}get labelId(){return`${this.baseId}-label`}get instructionsId(){return`${this.baseId}-instructions`}get errorsId(){return`${this.baseId}-errors`}get warningId(){return`${this.baseId}-warning`}get tipId(){return`${this.baseId}-tip`}get controlId(){return this.for||`${this.baseId}-control`}hasLabel(){return!!this.label||this.hasSlotController.test(`label`)}hasInstructions(){return!!this.instructions||this.hasSlotController.test(`instructions`)||this.hasSlotController.test(`hint`)}hasHeaderEnd(){return this.hasSlotController.test(`header-end`)}hasErrors(){return this.errors.length>0||this.hasSlotController.test(`errors`)}hasWarning(){return!!this.warning||this.hasSlotController.test(`warning`)}hasTip(){return!!this.tip||this.hasSlotController.test(`tip`)}getControlElement(){let[e]=this.controlSlot?.assignedElements({flatten:!0})??[];return e instanceof HTMLElement?e:this.for?this.getRootNode().getElementById(this.for):null}focusControl(){let e=this.getControlElement();e&&typeof e.focus==`function`&&e.focus()}syncControlAria(){let e=this.getControlElement();e&&I({control:e,labelId:this.labelId,instructionsId:this.instructionsId,errorsId:this.errorsId,warningId:this.warningId,tipId:this.tipId,controlId:this.controlId,hasLabel:this.hasLabel(),hasInstructions:this.hasInstructions(),hasErrors:this.hasErrors(),hasWarning:this.hasWarning(),hasTip:this.hasTip(),hasRequired:this.required,invalid:this.hasErrors()})}render(){let n=this.hasLabel(),a=this.hasInstructions(),b=this.hasHeaderEnd(),c=this.hasErrors(),d=this.hasWarning(),f=this.hasTip(),i=this.for||(n?this.controlId:g);return v`
            <div part="form-control" class="form-control">
                ${n||a||b?v`
                        <div
                            part="header"
                            class=${m({"form-control__header":!0,"form-control__header--with-end":b})}
                        >
                            <div class="form-control__header-main">
                                ${n?v`
                                        <label
                                            part="label"
                                            class="form-control__label"
                                            id=${this.labelId}
                                            for=${i}
                                            data-error=${c?`true`:g}
                                            @click=${this.onLabelClick}
                                        >
                                            <slot name="label">${this.label}</slot>
                                            ${this.required?v`
                                                    <span class="sr-only">Required</span>
                                                    <span class="form-control__required" aria-hidden="true">
                                                        ${w(e.asterisk)}
                                                    </span>
                                                `:g}
                                            ${this.translatable?v`
                                                    <span class="form-control__translatable">
                                                        ${t()}
                                                        <span class="sr-only">Translatable</span>
                                                    </span>
                                                `:g}
                                        </label>
                                    `:g}

                                ${a?v`
                                        <p
                                            part="instructions"
                                            class="form-control__instructions pk-inline-markdown"
                                            id=${this.instructionsId}
                                        >
                                            <slot name="instructions">${V(this.instructions)}</slot>
                                            <slot name="hint"></slot>
                                        </p>
                                    `:g}
                            </div>

                            ${b?v`
                                    <div part="header-end" class="form-control__header-end">
                                        <slot name="header-end"></slot>
                                    </div>
                                `:v`<slot name="header-end" hidden></slot>`}
                        </div>
                    `:g}

                <div part="control" class="form-control__control">
                    <slot @slotchange=${this.onControlSlotChange}></slot>
                </div>

                ${c?v`
                        <ul part="errors" class="form-control__errors pk-inline-markdown" id=${this.errorsId}>
                            ${this.errors.map(e=>v`<li>${V(e)}</li>`)}
                            <slot name="errors"></slot>
                        </ul>
                    `:g}

                ${d?v`
                        <div part="warning" class="form-control__warning" id=${this.warningId}>
                            <span class="form-control__warning-icon" aria-hidden="true">
                                ${w(e.triangleExclamation)}
                            </span>
                            <p class="form-control__warning-text pk-inline-markdown">
                                <slot name="warning">${V(this.warning)}</slot>
                            </p>
                        </div>
                    `:g}

                ${f?v`
                        <div part="tip" class="form-control__tip" id=${this.tipId}>
                            <span class="form-control__tip-icon" aria-hidden="true">
                                ${w(e.lightbulb)}
                            </span>
                            <p class="form-control__tip-text pk-inline-markdown">
                                <span class="sr-only">Tip: </span>
                                <slot name="tip">${V(this.tip)}</slot>
                            </p>
                        </div>
                    `:g}
            </div>
        `}};f([u()],U.prototype,`label`,void 0),f([u()],U.prototype,`instructions`,void 0),f([u({type:Boolean,reflect:!0})],U.prototype,`required`,void 0),f([u({type:Boolean,reflect:!0})],U.prototype,`translatable`,void 0),f([u()],U.prototype,`warning`,void 0),f([u()],U.prototype,`tip`,void 0),f([u({attribute:!1})],U.prototype,`errors`,void 0),f([u({reflect:!0})],U.prototype,`for`,void 0),f([c(`slot:not([name])`)],U.prototype,`controlSlot`,void 0),U=f([p(`pk-field`)],U);
//# sourceMappingURL=pk-field-DQAgpGwS-DuIFLRWK.js.map