import{D as e,E as t,b as s,d,f as i,g as a,k as o,n,p as c,u,v as l}from"./class-map-Dm-WMI5q.js";var r=class extends d{constructor(...e){super(...e),this.icon=``,this.name=``,this.unsubscribeRegistry=null}static{this.styles=s`
        :host {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: none;
            /* Square em box + slight baseline nudge for inline text. Flex
             * parents (e.g. button slots) should zero vertical-align. */
            width: 1em;
            height: 1em;
            line-height: 1;
            vertical-align: -0.125em;
        }

        svg {
            display: block;
            width: 100%;
            height: 100%;
            fill: currentColor;
            /* Allow intentional path overhang past the icon canvas. */
            overflow: visible;
        }
    `}connectedCallback(){super.connectedCallback(),this.unsubscribeRegistry=o(()=>{this.requestUpdate()})}disconnectedCallback(){this.unsubscribeRegistry?.(),this.unsubscribeRegistry=null,super.disconnectedCallback()}render(){let s=e(this.icon||this.name);return s?l`${n(t(s,{title:this.label}))}`:a}};i([u()],r.prototype,`icon`,void 0),i([u()],r.prototype,`name`,void 0),i([u()],r.prototype,`label`,void 0),r=i([c(`pk-icon`)],r);
//# sourceMappingURL=pk-icon-BXlb67Vu.js.map