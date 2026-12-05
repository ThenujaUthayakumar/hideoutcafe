/**
 * The Hide Out Cafe - Main Point of Sale Interactive Engine
 * (Clean + Fixed version)
 */

const PosApp = {
  state: {
    cart: [],
    orderType: 'dine_in',
    tableId: null,
    tableName: 'No Table',
    customer: null,
    discountType: 'percentage',
    discountValue: 0,
    promotionId: '',      // kept for backward-compat (single, used by setPromotion)
    promotionIds: [],     // multi-select: array of promotion id strings
    currencySymbol: 'Rs.',
    activeCategoryId: 'all',
    searchQuery: '',
    selectedProductForModal: null,
    customerSearchSequence: 0
  },

  escapeHtml(value) {
    const entities = {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    };
    return String(value == null ? '' : value).replace(/[&<>"']/g, character => entities[character]);
  },

  formatPrice(amount) {
    return parseFloat((Number(amount) || 0).toFixed(2)).toString();
  },

  init(settings = {}) {
    this.state.currencySymbol = settings.currencySymbol || 'Rs.';
    this.state.taxRate = parseFloat(settings.taxRate) || 0;
    this.state.serviceChargeRate = parseFloat(settings.serviceChargeRate) || 0;

    this.bindKeyboardShortcuts();
    this.syncPromotionCardSelection();
    (window.POS_ORDER_PROMOTIONS || []).forEach(promotion => {
      if (['bogo', 'buy_x_get_y', 'combo'].includes(promotion.promotion_type)) {
        this.renderPromotionModifiers(promotion.id, 1);
        if (promotion.promotion_type === 'combo') this.renderPromotionModifiers(promotion.id, 2);
      }
    });
    this.renderCart();
    this.filterProducts();
  },

  bindKeyboardShortcuts() {
    window.addEventListener('keydown', (e) => {
      if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName) && e.key !== 'F2' && e.key !== 'Escape') {
        return;
      }

      switch (e.key) {
        case 'F1':
          e.preventDefault();
          const search = document.getElementById('pos-search-input');
          if (search) search.focus();
          break;
        case 'F2':
          e.preventDefault();
          if (this.state.cart.length > 0) this.openCheckoutModal();
          break;
        case 'F4':
          e.preventDefault();
          this.holdCurrentOrder();
          break;
        case 'F9':
          e.preventDefault();
          this.confirmClearCart();
          break;
        case 'Escape':
          this.closeAllModals();
          break;
      }
    });
  },

  setCategory(catId) {
    this.state.activeCategoryId = catId;
    const categoryButtonId = String(catId).startsWith('promotion-products:') ? 'promotions' : String(catId);
    document.querySelectorAll('.cat-pill').forEach(btn => {
      if (btn.dataset.category === categoryButtonId) {
        btn.classList.add('active');
      } else {
        btn.classList.remove('active');
      }
    });
    const hint = document.getElementById('pos-promotion-hint');
    const allPromotions = window.POS_ORDER_PROMOTIONS || [];
    const selectedIds = this.state.promotionIds || (this.state.promotionId ? [this.state.promotionId] : []);
    const activePromotions = allPromotions.filter(item => selectedIds.includes(String(item.id)));
    if (hint && activePromotions.length > 0) {
      const names = activePromotions.map(p => p.name).join(', ');
      hint.textContent = `Active offer(s): ${names}. They will apply automatically when the required products are in the cart.`;
      hint.classList.remove('hidden');
    } else if (hint) {
      hint.classList.add('hidden');
    }
    const browseButton = document.getElementById('pos-promotion-back-button');
    if (browseButton) browseButton.classList.toggle('hidden', !String(catId).startsWith('promotion-products:'));
    this.filterProducts();
    this.renderCart();
  },

  setPromotion(promotionId) {
    this.togglePromotion(promotionId);
  },

  applyPromotionOffer(promotionId) {
    const id = String(promotionId);
    const promotion = (window.POS_ORDER_PROMOTIONS || []).find(item => String(item.id) === id);
    if (!promotion) return;
    const sets = Math.max(1, Math.min(99, Number(document.getElementById(`promotion-sets-${id}`)?.value) || 1));
    const selectedBuyId = Number(document.getElementById(`promotion-product-${id}`)?.value || 0);
    const selectedSecondId = Number(document.getElementById(`promotion-second-product-${id}`)?.value || 0);
    const readIds = value => String(value || '').split(',').map(Number).filter(Boolean);
    const buyIds = readIds(promotion.analysis_product_ids);
    const secondIds = readIds(promotion.second_product_ids);
    if (!buyIds.includes(selectedBuyId) || (promotion.promotion_type === 'combo' && !secondIds.includes(selectedSecondId))) {
      Toast.warning('Choose a valid product for each group in this offer.');
      return;
    }
    const rawProduct = productId => {
      const raw = document.getElementById(`product-raw-${productId}`);
      return raw ? JSON.parse(raw.textContent) : null;
    };
    const modifiersFor = group => {
      const container = document.getElementById(`promotion-modifiers-${id}-${group}`);
      if (!container) return [];
      return Array.from(container.querySelectorAll('input[type="radio"]:checked')).map(input => ({
        id: input.value,
        name: input.dataset.name,
        price: Number(input.dataset.price) || 0
      }));
    };
    const makeLine = (productId, quantity, reward = false, modifiers = []) => {
      const product = rawProduct(productId);
      if (!product) return null;
      return {
        productId: product.id, categoryId: product.category_id, name: product.name,
        variantName: null, unitPrice: Number(product.price) || 0,
        discountType: product.discount_type || 'percentage', discountValue: Number(product.discount_value) || 0,
        discountStart: product.discount_start || null, discountEnd: product.discount_end || null,
        modifiers: reward ? [] : modifiers, quantity, isPromotionReward: reward,
        promotionPromotionId: id, promotionOfferId: id
      };
    };
    const addConfiguredGroup = (lines, productId, quantity, group) => {
      const selectedModifiers = modifiersFor(group);
      const quantityInput = document.getElementById(`promotion-modifier-quantity-${id}-${group}`);
      const customizedQuantity = selectedModifiers.length && quantityInput
        ? Math.max(0, Math.min(quantity, Number(quantityInput.value) || 0))
        : 0;
      if (customizedQuantity > 0) lines.push(makeLine(productId, customizedQuantity, false, selectedModifiers));
      const plainQuantity = quantity - customizedQuantity;
      if (plainQuantity > 0) lines.push(makeLine(productId, plainQuantity));
    };
    const offerLines = [];
    const buyQuantity = Math.max(1, Number(promotion.analysis_buy_quantity || promotion.buy_quantity || 1)) * sets;
    addConfiguredGroup(offerLines, selectedBuyId, buyQuantity, 1);
    if (promotion.promotion_type === 'combo') {
      addConfiguredGroup(offerLines, selectedSecondId, Math.max(1, Number(promotion.second_buy_quantity || 1)) * sets, 2);
    } else {
      const rewardId = readIds(promotion.analysis_reward_product_ids)[0];
      const rewardQuantity = Math.max(1, Number(promotion.analysis_get_quantity || promotion.get_quantity || 1)) * sets;
      if (rewardId) offerLines.push(makeLine(rewardId, rewardQuantity, true));
    }
    if (offerLines.some(line => !line)) {
      Toast.error('A product in this offer is unavailable.');
      return;
    }
    this.state.cart = this.state.cart.filter(item => String(item.promotionOfferId || '') !== id);
    this.state.cart.push(...offerLines);
    if (!this.state.promotionIds.includes(id)) this.state.promotionIds.push(id);
    this.state.promotionId = id;
    this.syncPromotionCardSelection();
    this.renderCart();
    Toast.success(`${sets} ${sets === 1 ? 'offer set' : 'offer sets'} added`);
  },

  removePromotionOffer(promotionId) {
    const id = String(promotionId);
    this.state.cart = this.state.cart.filter(item => String(item.promotionOfferId || '') !== id);
    this.state.promotionIds = this.state.promotionIds.filter(selectedId => selectedId !== id);
    this.state.promotionId = this.state.promotionIds[this.state.promotionIds.length - 1] || '';
    this.syncPromotionCardSelection();
    this.renderCart();
  },

  renderPromotionModifiers(promotionId, group) {
    const id = String(promotionId);
    const selectId = group === 2 ? `promotion-second-product-${id}` : `promotion-product-${id}`;
    const productId = Number(document.getElementById(selectId)?.value || 0);
    const container = document.getElementById(`promotion-modifiers-${id}-${group}`);
    if (!container) return;
    const raw = productId ? document.getElementById(`product-raw-${productId}`) : null;
    if (!raw) {
      container.classList.add('hidden');
      container.innerHTML = '';
      return;
    }
    let product;
    try { product = JSON.parse(raw.textContent); } catch (error) {
      container.classList.add('hidden');
      container.innerHTML = '';
      return;
    }
    const modifiers = (window.POS_MODIFIERS || []).filter(modifier =>
      Number(modifier.product_category_id) === Number(product.category_id)
    );
    if (!modifiers.length) {
      container.classList.add('hidden');
      container.innerHTML = '';
      return;
    }
    container.classList.remove('hidden');
    const promotion = (window.POS_ORDER_PROMOTIONS || []).find(item => String(item.id) === id);
    const sets = Math.max(1, Number(document.getElementById(`promotion-sets-${id}`)?.value) || 1);
    const perSet = group === 2
      ? Math.max(1, Number(promotion?.second_buy_quantity || 1))
      : Math.max(1, Number(promotion?.analysis_buy_quantity || promotion?.buy_quantity || 1));
    const maxQuantity = perSet * sets;
    container.innerHTML = `<div class="mb-1 text-[10px] font-extrabold uppercase text-stone-300">Optional add-ons</div>` + modifiers.map(modifier => `
      <label class="flex cursor-pointer items-center justify-between gap-2 py-1 text-[10px] text-stone-200">
        <span><input type="radio" name="promotion-modifier-${id}-${group}" value="${Number(modifier.id)}" data-name="${this.escapeHtml(modifier.name)}" data-price="${Number(modifier.price) || 0}" class="mr-1.5 accent-emerald-500">${this.escapeHtml(modifier.name)}</span>
        <span class="text-stone-400">+ ${this.state.currencySymbol} ${(Number(modifier.price) || 0).toFixed(2)}</span>
      </label>`).join('') + `
      <label class="mt-1 block border-t border-stone-700 pt-2 text-[10px] font-bold text-stone-300">How many get these add-ons?
        <input type="number" min="0" max="${maxQuantity}" value="${maxQuantity}" id="promotion-modifier-quantity-${id}-${group}" data-quantity-max="${maxQuantity}" class="mt-1 w-full rounded-md border border-stone-700 bg-stone-800 px-2 py-1.5 text-xs text-white">
      </label>`;
  },

  updatePromotionModifierLimits(promotionId) {
    const id = String(promotionId);
    const promotion = (window.POS_ORDER_PROMOTIONS || []).find(item => String(item.id) === id);
    if (!promotion) return;
    const sets = Math.max(1, Number(document.getElementById(`promotion-sets-${id}`)?.value) || 1);
    [1, ...(promotion.promotion_type === 'combo' ? [2] : [])].forEach(group => {
      const quantityInput = document.getElementById(`promotion-modifier-quantity-${id}-${group}`);
      if (!quantityInput) return;
      const wasAllCustomized = Number(quantityInput.value) === Number(quantityInput.dataset.quantityMax);
      const perSet = group === 2
        ? Math.max(1, Number(promotion.second_buy_quantity || 1))
        : Math.max(1, Number(promotion.analysis_buy_quantity || promotion.buy_quantity || 1));
      const newMax = perSet * sets;
      quantityInput.max = String(newMax);
      if (wasAllCustomized || Number(quantityInput.value) > newMax) quantityInput.value = String(newMax);
      quantityInput.dataset.quantityMax = String(newMax);
    });
  },

  // Toggle a promotion in or out of the selected offers.
  togglePromotion(promotionId) {
    const id = String(promotionId);
    const idx = this.state.promotionIds.indexOf(id);
    const wasSelected = idx !== -1;
    const all = window.POS_ORDER_PROMOTIONS || [];
    const promotion = all.find(item => String(item.id) === id);
    if (idx === -1) {
      this.state.promotionIds.push(id);
      this.state.discountValue = 0;
      const discountInput = document.getElementById('discount_val_input');
      if (discountInput) discountInput.value = '0';
    } else {
      this.state.promotionIds.splice(idx, 1);
      this.state.cart = this.state.cart.filter(item => String(item.promotionOfferId || '') !== id);
    }
    // Keep backward-compat single field (last selected, or empty)
    this.state.promotionId = this.state.promotionIds.length > 0
      ? this.state.promotionIds[this.state.promotionIds.length - 1]
      : '';
    this.syncPromotionCardSelection();

    // Show conflict warning if multiple product-type promotions are selected
    this._updatePromotionConflictMsg();

    const productTypes = ['bogo', 'buy_x_get_y', 'combo'];
    if (!wasSelected && promotion && productTypes.includes(promotion.promotion_type)) {
      this.state.activeCategoryId = 'promotions';
    } else if (wasSelected && String(this.state.activeCategoryId) === `promotion-products:${id}`) {
      const nextProductPromotion = all.find(item => this.state.promotionIds.includes(String(item.id)) && productTypes.includes(item.promotion_type));
      this.state.activeCategoryId = nextProductPromotion
        ? `promotion-products:${nextProductPromotion.id}`
        : 'promotions';
    }
    document.querySelectorAll('.cat-pill').forEach(button => {
      button.classList.toggle('active', button.dataset.category === (String(this.state.activeCategoryId).startsWith('promotion-products:') ? 'promotions' : String(this.state.activeCategoryId)));
    });
    const browseButton = document.getElementById('pos-promotion-back-button');
    if (browseButton) browseButton.classList.toggle('hidden', !String(this.state.activeCategoryId).startsWith('promotion-products:'));
    const hint = document.getElementById('pos-promotion-hint');
    const selectedPromotions = all.filter(item => this.state.promotionIds.includes(String(item.id)));
    if (hint && selectedPromotions.length) {
      hint.textContent = `Selected: ${selectedPromotions.map(item => item.name).join(', ')}. Set the number of offer sets and choose eligible products on each card, then add the offer.`;
      hint.classList.remove('hidden');
    } else if (hint) {
      hint.classList.add('hidden');
    }
    this.filterProducts();
    this.renderCart();
  },

  syncPromotionCardSelection() {
    const selected = this.state.promotionIds || [];
    document.querySelectorAll('[data-promotion-card]').forEach(card => {
      const active = selected.includes(String(card.dataset.promotionCard));
      card.setAttribute('aria-pressed', active ? 'true' : 'false');
      card.classList.toggle('border-emerald-500', active);
      card.classList.toggle('ring-2', active);
      card.classList.toggle('ring-emerald-500/40', active);
      const stateLabel = card.querySelector('.promotion-card-state');
      if (stateLabel) {
        const promotion = (window.POS_ORDER_PROMOTIONS || []).find(item => String(item.id) === String(card.dataset.promotionCard));
        const hasProductChoices = promotion && ['bogo', 'buy_x_get_y', 'combo'].includes(promotion.promotion_type);
        stateLabel.textContent = active ? (hasProductChoices ? 'Selected - configure sets' : 'Selected - tap to remove') : 'Add offer';
        stateLabel.classList.toggle('border-emerald-500', active);
        stateLabel.classList.toggle('text-emerald-300', active);
      }
    });
  },

  _updatePromotionConflictMsg() {
    const msgBox = document.getElementById('promotion-conflict-msg');
    if (!msgBox) return;
    const all = window.POS_ORDER_PROMOTIONS || [];
    const productTypes = ['bogo', 'buy_x_get_y', 'combo'];
    const selectedProductTypes = this.state.promotionIds.filter(id => {
      const p = all.find(pr => String(pr.id) === id);
      return p && productTypes.includes(p.promotion_type);
    });
    if (selectedProductTypes.length > 1) {
      msgBox.classList.remove('hidden');
      msgBox.querySelector('span').textContent = 'Multiple product-based promotions selected. Each will be calculated independently.';
    } else {
      msgBox.classList.add('hidden');
    }
  },

  selectPromotion(promotionId, showProducts = true) {
    const promotion = (window.POS_ORDER_PROMOTIONS || []).find(item => String(item.id) === String(promotionId));
    this.state.promotionId = promotion ? String(promotion.id) : '';
    // Sync to multi array (single-promo path keeps backward compat)
    if (this.state.promotionId) {
      if (!this.state.promotionIds.includes(this.state.promotionId)) {
        this.state.promotionIds = [this.state.promotionId];
      }
    } else {
      this.state.promotionIds = [];
    }
    const select = document.getElementById('promotion_select');
    if (select) select.value = this.state.promotionId;

    if (promotion) {
      this.state.discountValue = 0;
      const discountInput = document.getElementById('discount_val_input');
      if (discountInput) discountInput.value = '0';
    }

    if (promotion && ['bogo', 'buy_x_get_y', 'combo'].includes(promotion.promotion_type)) {
      if (showProducts) {
        this.state.activeCategoryId = 'promotions';
        document.querySelectorAll('.cat-pill').forEach(button => {
          button.classList.toggle('active', button.dataset.category === 'promotions');
        });
        const hint = document.getElementById('pos-promotion-hint');
        if (hint) {
          const instructions = promotion.promotion_type === 'combo'
            ? 'Add the required quantity from each product group. The bundle price will be applied automatically.'
              : 'Add the qualifying buy items. When the offer qualifies, POS adds the free reward item to the bill automatically.';
          hint.textContent = `${promotion.name}: ${instructions}`;
          hint.classList.remove('hidden');
        }
      }
    } else if (showProducts && promotion) {
      this.setCategory('all');
      return;
    } else if (showProducts && String(this.state.activeCategoryId).startsWith('promotion-products:')) {
      this.state.activeCategoryId = 'all';
      this.setCategory('all');
      return;
    }

    this.filterProducts();
    this.renderCart();
  },

  filterProducts() {
    const query = this.state.searchQuery.toLowerCase().trim();
    const cat = this.state.activeCategoryId;
    const cards = document.querySelectorAll('.pos-product-card');
    const showPromotionList = cat === 'promotions';
    const promotionGrid = document.getElementById('pos-promotions-grid');
    const productGrid = document.getElementById('pos-products-grid');
    if (promotionGrid) promotionGrid.classList.toggle('hidden', !showPromotionList);
    if (productGrid) productGrid.classList.toggle('hidden', showPromotionList);
    const promotion = String(cat).startsWith('promotion-products:')
      ? (window.POS_ORDER_PROMOTIONS || []).find(item => String(item.id) === String(cat).slice('promotion-products:'.length))
      : null;
    const promotionProductIds = [];
    if (promotion) {
      const productGroups = ['bogo', 'buy_x_get_y'].includes(promotion.promotion_type)
        ? [promotion.analysis_product_ids, promotion.analysis_reward_product_ids]
        : [promotion.analysis_product_ids, promotion.second_product_ids];
      productGroups.forEach(value => {
        String(value || '').split(',').forEach(id => {
          const productId = Number(id.trim());
          if (productId) promotionProductIds.push(productId);
        });
      });
    }

    let visibleCount = 0;
    cards.forEach(card => {
      const cardCat = card.dataset.category;
      const productId = Number(card.dataset.productId);
      const cardName = (card.dataset.name || '').toLowerCase();
      const cardCode = (card.dataset.code || '').toLowerCase();

      const matchesCat = cat === 'all' || (promotion
        ? promotionProductIds.includes(productId)
        : !showPromotionList && cardCat == cat);
      const matchesQuery = (query === '' || cardName.includes(query) || cardCode.includes(query));

      if (matchesCat && matchesQuery) {
        card.classList.remove('hidden');
        visibleCount++;
      } else {
        card.classList.add('hidden');
      }
    });

    const emptyState = document.getElementById('pos-empty-products');
    if (emptyState) {
      emptyState.classList.toggle('hidden', visibleCount > 0 || showPromotionList);
    }
  },

  onSearch(query) {
    this.state.searchQuery = query;
    this.filterProducts();
  },

  selectProduct(productId) {
    const rawData = document.getElementById(`product-raw-${productId}`);
    if (!rawData) return;

    try {
      const product = JSON.parse(rawData.textContent);

      const hasVariants = product.variants && product.variants.length > 0;
      const hasModifiers = (window.POS_MODIFIERS || []).some(
        modifier => Number(modifier.product_category_id) === Number(product.category_id)
      );

      if (hasVariants || hasModifiers) {
        this.openModifierModal(product);
      } else {
        this.addItemToCart({
          productId: product.id,
          categoryId: product.category_id,
          name: product.name,
          variantName: null,
          unitPrice: parseFloat(product.price),
          discountType: product.discount_type || 'percentage',
          discountValue: parseFloat(product.discount_value) || 0,
          discountStart: product.discount_start || null,
          discountEnd: product.discount_end || null,
          modifiers: [],
          quantity: 1
        });
        SoundFX.click();
      }
    } catch (e) {
      console.error("Failed to parse product data", e);
    }
  },

  openModifierModal(product) {
    this.state.selectedProductForModal = product;

    document.getElementById('modal-product-name').textContent = product.name;
    const basePrice = parseFloat(product.price) || 0;
    const variants = product.variants || [];
    const showStartingPrice = basePrice <= 0 && variants.length > 0;
    const displayPrice = showStartingPrice
      ? Math.min(...variants.map(v => parseFloat(v.extra_price) || 0))
      : basePrice;
    document.getElementById('modal-product-price').textContent =
      `${showStartingPrice ? 'From ' : ''}${this.state.currencySymbol} ${displayPrice.toFixed(2)}`;
    const variantContainer = document.getElementById('modal-variants-list');
    if (variantContainer) {
      variantContainer.innerHTML = '';
      if (variants.length > 0) {
        document.getElementById('modal-variants-section').classList.remove('hidden');
        variants.forEach((v, idx) => {
          const isFirst = idx === 0;
          const variantPrice = parseFloat(v.extra_price) || 0;
          const extraText = showStartingPrice
            ? `${this.state.currencySymbol} ${variantPrice.toFixed(2)}`
            : variantPrice > 0 ? ` (+${this.state.currencySymbol} ${variantPrice.toFixed(2)})` : '';
          variantContainer.innerHTML += `
            <label class="flex items-center justify-between p-3 border rounded-xl cursor-pointer hover:border-red-600 transition bg-stone-50 has-[:checked]:bg-red-50 has-[:checked]:border-red-600">
              <div class="flex items-center gap-3">
                <input type="radio" name="modal_variant" value="${v.id}" data-name="${v.variant_name}" data-price="${v.extra_price}" ${isFirst ? 'checked' : ''} class="w-4 h-4 text-red-600 focus:ring-red-600">
                <span class="font-medium text-stone-800">${v.variant_name}</span>
              </div>
              <span class="text-sm font-semibold text-red-700">${extraText}</span>
            </label>
          `;
        });
      } else {
        document.getElementById('modal-variants-section').classList.add('hidden');
      }
    }

    const modContainer = document.getElementById('modal-modifiers-list');
    const productModifiers = (window.POS_MODIFIERS || []).filter(
      modifier => Number(modifier.product_category_id) === Number(product.category_id)
    );
    const modifierSection = document.getElementById('modal-modifiers-section');
    if (modContainer) {
      modContainer.innerHTML = '';
      if (modifierSection) modifierSection.classList.toggle('hidden', productModifiers.length === 0);
      productModifiers.forEach(mod => {
        const priceText = parseFloat(mod.price) > 0 ? `+${this.state.currencySymbol} ${parseFloat(mod.price).toFixed(2)}` : 'Free';
        const modifierName = this.escapeHtml(mod.name);
        modContainer.innerHTML += `
          <label class="flex items-center justify-between p-2.5 border rounded-xl cursor-pointer hover:border-red-600 transition bg-white text-xs has-[:checked]:bg-red-50 has-[:checked]:border-red-600">
            <div class="flex items-center gap-2">
              <input type="radio" name="modal_modifier" value="${Number(mod.id)}" data-name="${modifierName}" data-price="${Number(mod.price) || 0}" class="w-4 h-4 text-red-600 focus:ring-red-600">
              <span class="font-medium text-stone-800">${modifierName}</span>
            </div>
            <span class="font-bold text-red-700">${priceText}</span>
          </label>
        `;
      });
    }

    openModal('product-modifier-modal');
  },

  confirmModifierSelection() {
    const product = this.state.selectedProductForModal;
    if (!product) return;

    let basePrice = parseFloat(product.price);
    let variantName = null;

    const selectedVariant = document.querySelector('input[name="modal_variant"]:checked');
    if (selectedVariant) {
      variantName = selectedVariant.dataset.name;
      basePrice += parseFloat(selectedVariant.dataset.price || 0);
    }

    const selectedModifiers = [];
    document.querySelectorAll('input[name="modal_modifier"]:checked').forEach(chk => {
      selectedModifiers.push({
        id: chk.value,
        name: chk.dataset.name,
        price: parseFloat(chk.dataset.price || 0)
      });
    });

    this.addItemToCart({
      productId: product.id,
      categoryId: product.category_id,
      name: product.name,
      variantName: variantName,
      unitPrice: basePrice,
      discountType: product.discount_type || 'percentage',
      discountValue: parseFloat(product.discount_value) || 0,
      discountStart: product.discount_start || null,
      discountEnd: product.discount_end || null,
      modifiers: selectedModifiers,
      quantity: 1
    });

    closeModal('product-modifier-modal');
    SoundFX.click();
  },

  addItemToCart(item) {
    const modSig = (item.modifiers || []).map(m => m.name).sort().join('|');
    const signature = `${item.productId}_${item.variantName || 'default'}_${modSig}`;

    const existingIndex = this.state.cart.findIndex(c => c.signature === signature);
    if (existingIndex > -1) {
      this.state.cart[existingIndex].quantity += 1;
    } else {
      item.signature = signature;
      this.state.cart.push(item);
    }

    this.renderCart();
    Toast.success(`Added ${item.name} to cart`);
  },

  updateQuantity(index, delta) {
    if (!this.state.cart[index]) return;
    this.state.cart[index].quantity += delta;
    if (this.state.cart[index].quantity <= 0) {
      this.state.cart.splice(index, 1);
      SoundFX.error();
    } else {
      SoundFX.click();
    }
    this.renderCart();
  },

  setQuantity(index, value) {
    const item = this.state.cart[index];
    if (!item) return;

    const quantity = Number(value);
    if (!Number.isSafeInteger(quantity) || quantity < 1) {
      this.renderCart();
      return;
    }

    item.quantity = quantity;
    SoundFX.click();
    this.renderCart();
  },

  removeItem(index) {
    if (!this.state.cart[index]) return;
    this.state.cart.splice(index, 1);
    SoundFX.error();
    this.renderCart();
  },

  confirmClearCart() {
    if (this.state.cart.length === 0) return;
    confirmAction('Clear Cart?', 'Are you sure you want to empty all items from the current order?', 'Yes, Clear All').then(res => {
      if (res.isConfirmed) {
        this.clearCart();
        Toast.info('Cart cleared');
      }
    });
  },

  clearCart() {
    this.state.cart = [];
    const orderNotes = document.getElementById('pos-order-notes');
    if (orderNotes) orderNotes.value = '';
    this.updateOrderNotesButton();
    this.state.discountValue = 0;
    this.state.promotionId = '';
    this.state.promotionIds = [];
    this.syncPromotionCardSelection();
    this.state.activeCategoryId = 'all';
    const promotionSelect = document.getElementById('promotion_select');
    if (promotionSelect) promotionSelect.value = '';
    const promotionHint = document.getElementById('pos-promotion-hint');
    if (promotionHint) promotionHint.classList.add('hidden');
    document.querySelectorAll('.cat-pill').forEach(button => {
      button.classList.toggle('active', button.dataset.category === 'all');
    });
    this.state.tableId = null;
    this.state.tableName = 'No Table';
    this.state.customer = null;
    this.updateCustomerDisplay();
    this.filterProducts();
    this.renderCart();
  },

  setOrderType(type) {
    this.state.orderType = type;
    document.querySelectorAll('.order-type-btn').forEach(b => {
      if (b.dataset.type === type) {
        b.className = 'order-type-btn flex-1 py-2 px-3 rounded-lg text-xs font-bold uppercase transition bg-red-600 text-white shadow-md';
      } else {
        b.className = 'order-type-btn flex-1 py-2 px-3 rounded-lg text-xs font-bold uppercase transition bg-stone-100 text-stone-600 hover:bg-stone-200';
      }
    });

    if (type === 'dine_in') {
      document.getElementById('pos-table-selector-btn').classList.remove('hidden');
    } else {
      document.getElementById('pos-table-selector-btn').classList.add('hidden');
      this.state.tableId = null;
      this.state.tableName = 'No Table';
      document.getElementById('pos-selected-table-label').textContent = 'No Table';
    }

    this.renderCart();
  },

  selectTable(tableId, tableName) {
    this.state.tableId = tableId;
    this.state.tableName = tableName;
    document.getElementById('pos-selected-table-label').textContent = tableName;
    closeModal('table-selection-modal');
    Toast.success(`Table assigned: ${tableName}`);
  },

  selectCustomer(customer) {
    this.state.customer = customer;
    this.updateCustomerDisplay();
    this.renderCart();
    closeModal('customer-search-modal');
    Toast.success(`Customer set: ${customer.name}`);
  },

  updateCustomerDisplay() {
    const name = document.getElementById('pos-customer-name');
    const points = document.getElementById('pos-customer-points');
    if (name) name.textContent = this.state.customer ? this.state.customer.name : 'No Customer Selected';
    if (points) {
      points.textContent = this.state.customer
        ? `${Number(this.state.customer.points || this.state.customer.loyalty_points || 0).toFixed(2)} pts`
        : 'Optional';
    }
  },

  async searchCustomers(query) {
    const results = document.getElementById('cust-search-results');
    if (!results) return;

    const searchSequence = ++this.state.customerSearchSequence;
    try {
      const res = await fetch(`api/get_customers.php?q=${encodeURIComponent(query.trim())}`);
      const data = await res.json();
      if (!res.ok || !data.success) {
        throw new Error(data.message || 'Could not search customers');
      }
      if (searchSequence !== this.state.customerSearchSequence) return;

      results.replaceChildren();
      if (!data.customers || data.customers.length === 0) {
        results.textContent = 'No customers found.';
        results.className = 'space-y-2 max-h-60 overflow-y-auto text-xs text-stone-400';
        return;
      }

      results.className = 'space-y-2 max-h-60 overflow-y-auto';
      data.customers.forEach(customer => {
        const row = document.createElement('button');
        row.type = 'button';
        row.className = 'w-full flex items-center justify-between p-3 border border-stone-800 rounded-xl hover:border-red-600 hover:bg-stone-800/80 text-left transition';
        row.addEventListener('click', () => this.selectCustomer({
          id: customer.id,
          name: customer.name,
          phone: customer.phone,
          points: customer.loyalty_points,
          isFirstOrder: Boolean(Number(customer.is_first_order))
        }));

        const details = document.createElement('span');
        const name = document.createElement('span');
        name.className = 'block font-bold text-xs text-white';
        name.textContent = customer.name;
        const phone = document.createElement('span');
        phone.className = 'block text-[11px] text-stone-400';
        phone.textContent = customer.phone || '';
        details.append(name, phone);
        if (customer.is_birthday) {
          const birthday = document.createElement('span');
          birthday.className = 'block mt-1 text-[10px] font-bold text-amber-300';
          const icon = document.createElement('i');
          icon.className = 'fa-solid fa-cake-candles mr-1';
          birthday.append(icon, document.createTextNode('Happy Birthday!'));
          details.appendChild(birthday);
        }

        const loyaltyPoints = document.createElement('span');
        loyaltyPoints.className = 'text-xs font-extrabold text-red-400 bg-red-950/70 border border-red-900 px-2 py-0.5 rounded-lg';
        loyaltyPoints.textContent = `${Number(customer.loyalty_points || 0).toFixed(2)} pts`;

        row.append(details, loyaltyPoints);
        results.appendChild(row);
      });
    } catch (error) {
      if (searchSequence !== this.state.customerSearchSequence) return;
      console.error('Customer search error:', error);
      results.textContent = 'Could not load customers. Please try again.';
      Toast.error('Could not search customers');
    }
  },

  getCalculations() {
    let subtotal = 0;
    let productDiscount = 0;
    let eligibleSubtotal = 0;
    let minimumEligibleLine = 0;
    const now = Date.now();
    const promotionLines = [];

    this.state.cart.forEach(item => {
      let itemUnit = parseFloat(item.unitPrice) || 0;

      if (item.modifiers && item.modifiers.length > 0) {
        item.modifiers.forEach(m => {
          itemUnit += parseFloat(m.price || 0);
        });
      }

      const lineSubtotal = itemUnit * item.quantity;
      subtotal += lineSubtotal;

      const start = item.discountStart ? new Date(item.discountStart.replace(' ', 'T')).getTime() : null;
      const end = item.discountEnd ? new Date(item.discountEnd.replace(' ', 'T')).getTime() : null;
      const active = (!start || now >= start) && (!end || now <= end);
      let lineDiscount = 0;
      if (active && item.discountValue > 0) {
        const discount = item.discountType === 'fixed'
          ? item.discountValue * item.quantity
          : (lineSubtotal * item.discountValue) / 100;
        lineDiscount = Math.min(lineSubtotal, discount);
        productDiscount += lineDiscount;
      } else {
        if (!item.isPromotionReward) {
          eligibleSubtotal += lineSubtotal;
          minimumEligibleLine = minimumEligibleLine === 0
            ? lineSubtotal / item.quantity
            : Math.min(minimumEligibleLine, lineSubtotal / item.quantity);
        }
      }
      promotionLines.push({
        product_id: Number(item.productId),
        quantity: Number(item.quantity),
        subtotal: lineSubtotal,
        promotion_discount: lineDiscount,
        promotion_id: item.promotionPromotionId || null,
        modifiers: item.modifiers || []
      });
    });

    const afterProductDiscount = Math.max(0, subtotal - productDiscount);
    const promotionSpendSubtotal = Math.max(0, subtotal - promotionLines.reduce(
      (sum, line) => sum + (line.promotion_id ? line.subtotal : 0), 0
    ));
    let orderDiscount = 0;

    if (this.state.discountType === 'percentage') {
      orderDiscount = (eligibleSubtotal * (parseFloat(this.state.discountValue) || 0)) / 100;
    } else {
      orderDiscount = parseFloat(this.state.discountValue) || 0;
    }

    orderDiscount = Math.min(eligibleSubtotal, orderDiscount);

    // --- Multi-promotion support ---
    const allPromotions = window.POS_ORDER_PROMOTIONS || [];
    const selectedIds = this.state.promotionIds && this.state.promotionIds.length > 0
      ? this.state.promotionIds
      : (this.state.promotionId ? [this.state.promotionId] : []);
    const selectedPromotions = allPromotions.filter(p => selectedIds.includes(String(p.id)));

    let promotionOfferDiscount = 0;
    // Per-promotion discount details for display
    const promotionDetails = [];

    if (selectedPromotions.length > 0) {
      const readIds = value => String(value || '').split(',').map(Number).filter(Boolean);
      const countFor = (ids, promotionId = null) => {
        const hasTaggedLines = promotionId && promotionLines.some(line => ids.includes(line.product_id) && String(line.promotion_id || '') === String(promotionId));
        return promotionLines.reduce((count, line) => count + (ids.includes(line.product_id)
          && (!hasTaggedLines || String(line.promotion_id || '') === String(promotionId)) ? line.quantity : 0), 0);
      };
      const addonTotalFor = (ids, promotionId) => promotionLines.reduce((total, line) => {
        if (!ids.includes(line.product_id) || String(line.promotion_id || '') !== String(promotionId)) return total;
        const perItemAddons = (line.modifiers || []).reduce((sum, modifier) => sum + Math.max(0, Number(modifier.price) || 0), 0);
        return total + perItemAddons * Math.max(0, Number(line.quantity) || 0);
      }, 0);
      const unitPricesFor = (ids, promotionId = null) => {
        const prices = [];
        const taggedRewardsExist = promotionId && promotionLines.some(line =>
          ids.includes(line.product_id) && String(line.promotion_id || '') === String(promotionId)
        );
        promotionLines.forEach(line => {
          if (!ids.includes(line.product_id)) return;
          if (taggedRewardsExist && String(line.promotion_id || '') !== String(promotionId)) return;
          const quantity = Math.max(0, line.quantity);
          const unitPrice = Math.max(0, line.subtotal - line.promotion_discount) / (quantity || 1);
          for (let i = 0; i < quantity; i++) prices.push(unitPrice);
        });
        return prices.sort((a, b) => b - a);
      };

      selectedPromotions.forEach(selectedPromotion => {
        let promoDiscount = 0;
        let freeProductsDesc = [];

        if (['bogo', 'buy_x_get_y', 'combo'].includes(selectedPromotion.promotion_type)) {
          const buyIds = readIds(selectedPromotion.analysis_product_ids);
          const secondIds = readIds(selectedPromotion.second_product_ids);
          const buyQuantity = Math.max(1, Number(selectedPromotion.analysis_buy_quantity || selectedPromotion.buy_quantity || 1));
          const getQuantity = Math.max(1, Number(selectedPromotion.analysis_get_quantity || selectedPromotion.get_quantity || 1));
          const secondBuyQuantity = Math.max(1, Number(selectedPromotion.second_buy_quantity || 1));

          const groupsOverlap = buyIds.some(id => secondIds.includes(id));
          if (selectedPromotion.promotion_type === 'combo' && secondIds.length && !groupsOverlap) {
            let groups = buyIds.length ? Math.floor(countFor(buyIds, selectedPromotion.id) / buyQuantity) : 0;
            groups = Math.min(groups, Math.floor(countFor(secondIds, selectedPromotion.id) / secondBuyQuantity));
            const firstPrices = unitPricesFor(buyIds, selectedPromotion.id);
            const secondPrices = unitPricesFor(secondIds, selectedPromotion.id);
            const firstNeeded = buyQuantity * groups;
            const secondNeeded = secondBuyQuantity * groups;
            if (firstPrices.length >= firstNeeded && secondPrices.length >= secondNeeded) {
              const bundleSubtotal = firstPrices.slice(0, firstNeeded).reduce((sum, price) => sum + price, 0)
                + secondPrices.slice(0, secondNeeded).reduce((sum, price) => sum + price, 0);
              const addonTotal = addonTotalFor([...buyIds, ...secondIds], selectedPromotion.id);
              promoDiscount = Math.max(0, bundleSubtotal - (Number(selectedPromotion.discount_value || 0) * groups + addonTotal));
            }
          } else if (['bogo', 'buy_x_get_y'].includes(selectedPromotion.promotion_type)) {
            // Eligible products are alternatives within one offer. Count their combined quantity.
            const groups = Math.floor(countFor(buyIds, selectedPromotion.id) / buyQuantity);
            const freeQuantity = groups * getQuantity;
            const rewardIds = readIds(selectedPromotion.analysis_reward_product_ids);
            const rewardPrices = unitPricesFor(rewardIds, selectedPromotion.id);
            const rewardsOverlap = buyIds.some(productId => rewardIds.includes(productId));
            if (freeQuantity > 0 && !rewardsOverlap && rewardPrices.length >= freeQuantity) {
              promoDiscount = rewardPrices.slice(0, freeQuantity).reduce((sum, price) => sum + price, 0);
              // Build free product description for cart display
              const freeProduct = document.getElementById(`product-raw-${rewardIds[0]}`);
              let freeProductName = 'reward item';
              if (freeProduct) {
                try { freeProductName = JSON.parse(freeProduct.textContent).name || freeProductName; } catch (error) {}
              }
              freeProductsDesc.push(`${freeQuantity} × ${freeProductName} FREE`);
            }
          }
          orderDiscount = 0;
        } else {
          const type = selectedPromotion.promotion_type;
          const qualifies = type === 'minimum_spend'
            ? promotionSpendSubtotal >= Number(selectedPromotion.minimum_spend || 0)
            : type === 'loyalty'
              ? this.state.customer && Number(this.state.customer.points || this.state.customer.loyalty_points || 0) >= Number(selectedPromotion.minimum_points || 0)
              : type === 'first_order'
                ? this.state.customer && this.state.customer.isFirstOrder
                : true;
          if (qualifies) {
            const selectedDiscount = selectedPromotion.discount_type === 'percentage'
              ? eligibleSubtotal * Number(selectedPromotion.discount_value || 0) / 100
              : Number(selectedPromotion.discount_value || 0);
            promoDiscount = Math.min(
              Math.max(0, eligibleSubtotal - minimumEligibleLine),
              Math.max(0, selectedDiscount)
            );
            orderDiscount = 0;
          }
        }

        if (promoDiscount > 0 || freeProductsDesc.length > 0) {
          promotionOfferDiscount += promoDiscount;
          promotionDetails.push({
            id: selectedPromotion.id,
            name: selectedPromotion.name,
            type: selectedPromotion.promotion_type,
            discount: promoDiscount,
            freeProducts: freeProductsDesc
          });
        }
      });
    }

    // A free reward may make its whole line zero. Do not reserve one unit as
    // payable when applying promotion discounts; only the total bill is the cap.
    const maxPromotionOfferDiscount = Math.max(0, subtotal - productDiscount - orderDiscount);
    promotionOfferDiscount = Math.min(promotionOfferDiscount, maxPromotionOfferDiscount);
    const discount = productDiscount + orderDiscount + promotionOfferDiscount;

    const netSubtotal = Math.max(0, afterProductDiscount - orderDiscount - promotionOfferDiscount);
    const taxAmount = netSubtotal * (this.state.taxRate || 0) / 100;
    const serviceCharge = netSubtotal * (this.state.serviceChargeRate || 0) / 100;
    const grandTotal = netSubtotal + taxAmount + serviceCharge;

    return {
      subtotal,
      productDiscount,
      promotionOfferDiscount,
      orderDiscount,
      discount,
      taxAmount,
      serviceCharge,
      grandTotal,
      eligibleSubtotal,
      minimumEligibleLine,
      promotionDetails,
      selectedPromotions
    };
  },

  renderCart() {
    this.syncPromotionRewardItems();
    const cartContainer = document.getElementById('pos-cart-items');
    const badge = document.getElementById('pos-cart-count');
    const calc = this.getCalculations();
    const now = Date.now();

    if (badge) badge.textContent = this.state.cart.reduce((sum, item) => sum + item.quantity, 0);

    if (!cartContainer) return;

    if (this.state.cart.length === 0) {
      cartContainer.innerHTML = `
        <div class="flex flex-col items-center justify-center h-full py-16 text-stone-400">
          <i class="fa-solid fa-mug-saucer text-5xl mb-3 text-stone-300"></i>
          <p class="text-sm font-semibold">Your cart is empty</p>
          <p class="text-xs text-stone-400 mt-1">Tap items on the left to start order</p>
        </div>
      `;
    } else {
      cartContainer.innerHTML = '';
      this.state.cart.forEach((item, index) => {
        let modTotal = 0;
        let modsBadges = '';
        if (item.modifiers && item.modifiers.length > 0) {
          modsBadges = item.modifiers.map(m => {
            const modifierPrice = parseFloat(m.price || 0);
            modTotal += modifierPrice;
            return `<span class="inline-block bg-red-100 text-red-900 text-[10px] px-1.5 py-0.5 rounded font-medium mr-1 mb-1">+ ${this.escapeHtml(m.name)} ${this.formatPrice(modifierPrice)}</span>`;
          }).join('');
        }

        const itemSubtotal = (item.unitPrice + modTotal) * item.quantity;
        const itemStart = item.discountStart ? new Date(item.discountStart.replace(' ', 'T')).getTime() : null;
        const itemEnd = item.discountEnd ? new Date(item.discountEnd.replace(' ', 'T')).getTime() : null;
        const itemDiscountActive = (!itemStart || now >= itemStart) && (!itemEnd || now <= itemEnd);
        const itemDiscount = itemDiscountActive && item.discountValue > 0
          ? Math.min(itemSubtotal, item.discountType === 'fixed' ? item.discountValue * item.quantity : itemSubtotal * item.discountValue / 100)
          : 0;
        const itemTotal = item.isPromotionReward ? 0 : itemSubtotal - itemDiscount;
        const variantHtml = item.variantName
          ? `<span class="text-xs text-stone-500 font-normal">${this.escapeHtml(item.variantName)} · ${this.formatPrice(item.unitPrice)}</span>`
          : '';
        const basePriceHtml = !item.variantName
          ? `<p class="text-xs font-bold text-red-600 mt-0.5">${this.formatPrice(item.unitPrice)}</p>`
          : '';
        cartContainer.innerHTML += `
          <div class="flex items-start justify-between p-3 border border-stone-200 rounded-xl bg-white hover:bg-stone-50 transition group">
            <div class="flex-1 pr-2">
              <h4 class="font-semibold text-stone-800 text-sm leading-tight">${item.name} ${variantHtml}</h4>
              ${item.isPromotionReward ? `<p class="text-xs font-bold text-emerald-700 mt-0.5">FREE · promotion reward</p>` : basePriceHtml}
              ${modsBadges ? `<div class="mt-1.5 flex flex-wrap">${modsBadges}</div>` : ''}
            </div>
            <div class="flex flex-col items-end gap-1.5">
              <span class="text-[10px] font-semibold text-stone-500">Line total</span>
              <span class="font-bold text-stone-900 text-sm">${item.isPromotionReward ? 'FREE' : this.formatPrice(itemTotal)}</span>
              ${item.promotionOfferId ? `<div class="flex flex-col items-end gap-1"><span class="text-[10px] text-emerald-700">Promotion set × ${item.quantity}</span><button type="button" onclick="PosApp.removePromotionOffer('${item.promotionOfferId}')" class="text-[10px] font-bold text-rose-600">Remove offer</button></div>` : item.isPromotionReward ? '' : `<div class="flex items-center border border-stone-300 rounded-lg overflow-hidden bg-white shadow-xs">
                <button onclick="PosApp.updateQuantity(${index}, -1)" class="w-6 h-6 flex items-center justify-center text-stone-600 hover:bg-stone-100 active:bg-stone-200">
                  <i class="fa-solid fa-minus text-[10px]"></i>
                </button>
                <input type="number" min="1" step="1" inputmode="numeric" aria-label="Quantity for ${this.escapeHtml(item.name)}" onchange="PosApp.setQuantity(${index}, this.value)" value="${item.quantity}" class="w-12 h-7 text-center text-xs font-bold text-stone-800 border-x border-stone-200 focus:outline-none focus:ring-2 focus:ring-red-500">
                <button onclick="PosApp.updateQuantity(${index}, 1)" class="w-6 h-6 flex items-center justify-center text-stone-600 hover:bg-stone-100 active:bg-stone-200">
                  <i class="fa-solid fa-plus text-[10px]"></i>
                </button>
              </div>`}
            </div>
          </div>
        `;
      });
    }

    document.getElementById('pos-subtotal').textContent = `${this.state.currencySymbol} ${calc.subtotal.toFixed(2)}`;
    const totalDiscountElement = document.getElementById('pos-total-discount');
    if (totalDiscountElement) totalDiscountElement.textContent = `-${this.state.currencySymbol} ${calc.discount.toFixed(2)}`;
    document.getElementById('pos-grand-total').textContent = `${this.state.currencySymbol} ${calc.grandTotal.toFixed(2)}`;

    // Show per-promotion breakdown below cart
    let promoSummaryHtml = '';
    if (calc.promotionDetails && calc.promotionDetails.length > 0) {
      promoSummaryHtml = calc.promotionDetails.map(pd => {
        let badge = '';
        if (['bogo', 'buy_x_get_y'].includes(pd.type)) {
          badge = `<span class="ml-1 text-[9px] font-bold bg-emerald-800 text-emerald-200 px-1.5 py-0.5 rounded">FREE ITEM</span>`;
        }
        const freeDesc = pd.freeProducts.length > 0 ? `<span class="block text-[10px] text-emerald-400">${pd.freeProducts.join(', ')}</span>` : '';
        return `<div class="flex items-start justify-between text-[11px] text-emerald-300 font-semibold">
          <span>${this.escapeHtml(pd.name)}${badge}${freeDesc}</span>
          <span class="ml-2 whitespace-nowrap text-rose-400">-${this.state.currencySymbol} ${pd.discount.toFixed(2)}</span>
        </div>`;
      }).join('');
      promoSummaryHtml = `<div class="mx-2 mb-1 p-2 rounded-xl border border-emerald-900/50 bg-emerald-950/20 space-y-1">${promoSummaryHtml}</div>`;
    }
    const existingPromoSummary = document.getElementById('pos-promo-summary');
    if (existingPromoSummary) existingPromoSummary.remove();
    if (promoSummaryHtml) {
      const cartContainer = document.getElementById('pos-cart-items');
      if (cartContainer && this.state.cart.length > 0) {
        const promoDiv = document.createElement('div');
        promoDiv.id = 'pos-promo-summary';
        promoDiv.innerHTML = promoSummaryHtml;
        cartContainer.parentNode.insertBefore(promoDiv, cartContainer.nextSibling);
      }
    }

    const payBtnTotal = document.getElementById('pos-pay-btn-amount');
    if (payBtnTotal) payBtnTotal.textContent = `${this.state.currencySymbol} ${calc.grandTotal.toFixed(2)}`;
  },

  syncPromotionRewardItems() {
    // Promotion quantities and product choices are explicit cart entries created
    // by applyPromotionOffer(); never infer free quantities from unrelated items.
  },

  openCheckoutModal() {
    if (this.state.cart.length === 0) {
      Toast.warning('Cart is empty. Please add items to checkout.');
      return;
    }

    const calc = this.getCalculations();
    document.getElementById('pay-modal-total').textContent = `${this.state.currencySymbol} ${calc.grandTotal.toFixed(2)}`;

    openModal('pos-checkout-modal');
  },

  openOrderNotesModal() {
    const savedNotes = document.getElementById('pos-order-notes');
    const notesInput = document.getElementById('pos-order-notes-input');
    if (savedNotes && notesInput) notesInput.value = savedNotes.value;
    openModal('order-notes-modal');
  },

  saveOrderNotes() {
    const savedNotes = document.getElementById('pos-order-notes');
    const notesInput = document.getElementById('pos-order-notes-input');
    if (savedNotes && notesInput) savedNotes.value = notesInput.value.trim();
    this.updateOrderNotesButton();
    closeModal('order-notes-modal');
  },

  updateOrderNotesButton() {
    const savedNotes = document.getElementById('pos-order-notes');
    const status = document.getElementById('pos-order-notes-status');
    if (status) status.textContent = savedNotes && savedNotes.value ? 'Added' : 'Optional';
  },

  async submitOrder() {
    if (this.state.cart.length === 0) return;

    const calc = this.getCalculations();

    const payload = {
      order_type: this.state.orderType,
      table_id: this.state.tableId,
      customer_id: this.state.customer ? this.state.customer.id : null,
      discount_type: this.state.discountType,
      discount_value: this.state.discountValue,
      discount_amount: calc.discount,
      promotion_id: this.state.promotionId,
      promotion_ids: this.state.promotionIds && this.state.promotionIds.length > 0
        ? this.state.promotionIds
        : (this.state.promotionId ? [this.state.promotionId] : []),
      promotion_discount: calc.productDiscount,
      promotion_details: calc.promotionDetails || [],
      normal_discount: calc.orderDiscount,
      subtotal: calc.subtotal,
      tax_amount: calc.taxAmount,
      service_charge: calc.serviceCharge,
      grand_total: calc.grandTotal,
      order_status: 'pending',
      notes: document.getElementById('pos-order-notes') ? document.getElementById('pos-order-notes').value : '',
      items: this.state.cart.map(i => ({
        product_id: i.productId,
        product_name: i.name,
        variant_name: i.variantName,
        unit_price: i.unitPrice,
        quantity: i.quantity,
        subtotal: (i.unitPrice + (i.modifiers || []).reduce((s, m) => s + parseFloat(m.price || 0), 0)) * i.quantity,
        modifiers: i.modifiers || [],
        promotion_id: i.promotionPromotionId || null,
      }))
    };

    try {
      const submitBtn = document.getElementById('pay-confirm-btn');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = `<i class="fa-solid fa-spinner fa-spin mr-2"></i> Processing...`;
      }

      const res = await fetch('api/pos_checkout.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });

      const responseText = await res.text();
      let data;
      try {
        data = JSON.parse(responseText);
      } catch (parseErr) {
        console.error("Server raw response:", responseText);
        throw new Error("Invalid response from server");
      }

      if (data.success) {
        SoundFX.success();
        closeModal('pos-checkout-modal');
        this.showReceiptModal(data.order);
        this.printKitchenTicketDirect(data.order.id);
        this.clearCart();
      } else {
        Toast.error(data.message || 'Transaction failed');
        SoundFX.error();
      }
    } catch (err) {
      console.error("Checkout error:", err);
      Toast.error('Error processing checkout: ' + err.message);
    } finally {
      const submitBtn = document.getElementById('pay-confirm-btn');
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = `<i class="fa-solid fa-paper-plane mr-2"></i> Send to Kitchen`;
      }
    }
  },

  showReceiptModal(order) {
    const receiptFrame = document.getElementById('thermal-receipt-frame');
    const receiptModal = document.getElementById('receipt-success-modal');
    if (receiptFrame) {
      receiptFrame.src = `print_receipt.php?id=${order.id}&copy=kitchen&embed=1`;
    }
    if (receiptModal) receiptModal.dataset.orderId = order.id;
    document.getElementById('receipt-invoice-no').textContent = order.invoice_no;
    openModal('receipt-success-modal');
  },

  // ===================== PRINTING (QZ) =====================
  printKitchenTicketDirect(orderId) {
    if (window.qz && window.QZ_PRINT_SETTINGS) {
      this.printCopiesToConfiguredPrinters(orderId, ['kitchen']).catch((error) => {
        console.error('QZ Kitchen Print Error:', error);
        Toast.error('QZ printing failed. Opening browser print instead.');
        this.openKitchenPrintDialog(orderId);
      });
      return;
    }

    Toast.warning('QZ Tray not detected. Using browser print.');
    this.openKitchenPrintDialog(orderId);
  },

  openKitchenPrintDialog(orderId) {
    const printWindow = window.open(
      `print_receipt.php?id=${orderId}&copy=kitchen&auto_print=1`,
      '_blank',
      'width=400,height=600'
    );
    if (printWindow) printWindow.focus();
  },

  printReceiptDirect(orderId) {
    if (window.qz && window.QZ_PRINT_SETTINGS) {
      this.printCopiesToConfiguredPrinters(orderId, ['main']).catch((error) => {
        console.error('QZ Direct Print Error:', error);
        Toast.error('QZ printing failed. Opening browser print instead.');
        this.openReceiptPrintDialogs(orderId);
      });
      return;
    }

    console.warn('QZ not available');
    Toast.warning('QZ Tray not detected. Using browser print.');
    this.openReceiptPrintDialogs(orderId);
  },

  openReceiptPrintDialogs(orderId) {
    const printWindow = window.open(
      `print_receipt.php?id=${orderId}&copy=main&auto_print=1`,
      '_blank',
      'width=400,height=600'
    );
    if (printWindow) printWindow.focus();
  },

  async printCopiesToConfiguredPrinters(orderId, copies) {
    try {
      if (!qz.websocket.isActive()) {
        console.log('Connecting to QZ Tray...');
        await qz.websocket.connect();
      }

      for (const copy of copies) {
        const printerName = copy === 'kitchen'
          ? window.QZ_PRINT_SETTINGS.kitchenPrinter
          : window.QZ_PRINT_SETTINGS.mainPrinter;
        console.log(`Printing ${copy} → ${printerName}`);
        const receiptHtml = await this.loadReceiptDocument(orderId, copy);

        const printerConfig = qz.configs.create(printerName);

        await qz.print(printerConfig, [{
          type: 'html',
          format: 'plain',
          data: receiptHtml
        }]);

        console.log(`${copy} printed successfully`);
      }

      await qz.websocket.disconnect();
      Toast.success(copies[0] === 'kitchen' ? 'Kitchen ticket sent to printer.' : 'Customer bill sent to printer.');
    } catch (err) {
      console.error('printReceiptsToConfiguredPrinters error:', err);
      throw err;
    }
  },

  loadReceiptDocument(orderId, copy) {
    return new Promise((resolve, reject) => {
      const frame = document.createElement('iframe');
      frame.hidden = true;
      frame.src = `print_receipt.php?id=${encodeURIComponent(orderId)}&copy=${copy}&embed=1`;

      frame.onload = () => {
        try {
          resolve(frame.contentDocument.documentElement.outerHTML);
        } catch (error) {
          reject(error);
        } finally {
          frame.remove();
        }
      };

      frame.onerror = () => {
        frame.remove();
        reject(new Error(`Could not load ${copy} receipt`));
      };

      document.body.appendChild(frame);
    });
  },

  // ===================== HOLD ORDERS =====================
  async holdCurrentOrder() {
    if (this.state.cart.length === 0) {
      Toast.warning('Cannot hold an empty cart');
      return;
    }

    const { value: refName } = await Swal.fire({
      title: 'Hold / Park Order',
      input: 'text',
      inputLabel: 'Reference / Customer Name',
      inputValue: this.state.tableName !== 'No Table' ? this.state.tableName : (this.state.customer ? this.state.customer.name : 'Cart #' + Math.floor(Math.random() * 1000)),
      showCancelButton: true,
      confirmButtonColor: '#dc2626',
      confirmButtonText: 'Hold Order'
    });

    if (!refName) return;

    try {
      const res = await fetch('api/hold_order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'hold',
          hold_reference: refName,
          customer_id: this.state.customer ? this.state.customer.id : null,
          customer_name: this.state.customer ? this.state.customer.name : 'Walk-in Customer',
          table_id: this.state.tableId,
          order_type: this.state.orderType,
          cart_json: JSON.stringify({
            items: this.state.cart,
            notes: document.getElementById('pos-order-notes')?.value.trim() || ''
          }),
          total_amount: this.getCalculations().grandTotal
        })
      });
      const data = await res.json();
      if (data.success) {
        Toast.success('Order held successfully');
        this.clearCart();
      } else {
        throw new Error(data.message || 'Failed to hold order');
      }
    } catch (error) {
      console.error('Hold order error:', error);
      Toast.error(error.message || 'Failed to hold order');
    }
  },

  async openHeldOrdersModal() {
    try {
      const res = await fetch('api/hold_order.php?action=list');
      const data = await res.json();
      const list = document.getElementById('held-orders-list');
      if (!list) return;

      if (!data.orders || data.orders.length === 0) {
        list.innerHTML = `<div class="p-8 text-center text-stone-400 font-medium">No held orders found</div>`;
      } else {
        list.innerHTML = '';
        data.orders.forEach(ho => {
          list.innerHTML += `
            <div class="flex items-center justify-between p-4 bg-white border border-stone-200 rounded-xl hover:border-red-600 transition shadow-xs">
              <div>
                <h4 class="font-bold text-stone-900">${ho.hold_reference}</h4>
                <p class="text-xs text-stone-500 mt-0.5">Held on: ${ho.created_at} | ${ho.order_type.toUpperCase()}</p>
                <span class="font-bold text-red-600 text-sm mt-1 inline-block">${this.state.currencySymbol} ${parseFloat(ho.total_amount).toFixed(2)}</span>
              </div>
              <div class="flex items-center gap-2">
                <button onclick="PosApp.recallHeldOrder(${ho.id})" class="px-3 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-bold transition">
                  <i class="fa-solid fa-arrow-rotate-left mr-1"></i> Recall
                </button>
                <button onclick="PosApp.deleteHeldOrder(${ho.id})" class="p-2 text-rose-600 hover:bg-rose-50 rounded-lg text-xs transition">
                  <i class="fa-solid fa-trash"></i>
                </button>
              </div>
            </div>
          `;
        });
      }
      openModal('held-orders-modal');
    } catch (e) {
      Toast.error('Could not load held orders');
    }
  },

  async recallHeldOrder(heldId) {
    try {
      const res = await fetch(`api/hold_order.php?action=recall&id=${heldId}`);
      const data = await res.json();
      if (data.success) {
        const heldOrder = JSON.parse(data.order.cart_json);
        if (Array.isArray(heldOrder)) {
          this.state.cart = heldOrder;
          document.getElementById('pos-order-notes').value = '';
        } else if (heldOrder && Array.isArray(heldOrder.items)) {
          this.state.cart = heldOrder.items;
          document.getElementById('pos-order-notes').value = String(heldOrder.notes || '');
        } else {
          throw new Error('Held order data is invalid.');
        }
        this.updateOrderNotesButton();
        this.state.orderType = data.order.order_type || 'dine_in';
        this.state.tableId = data.order.table_id;
        this.state.customer = data.customer
          ? { ...data.customer, isFirstOrder: Boolean(Number(data.customer.is_first_order)) }
          : null;
        this.updateCustomerDisplay();
        this.setOrderType(this.state.orderType);
        this.renderCart();
        closeModal('held-orders-modal');
        Toast.success('Held order loaded');
      } else {
        throw new Error(data.message || 'Failed to recall order');
      }
    } catch (error) {
      console.error('Recall held order error:', error);
      Toast.error(error.message || 'Failed to recall order');
    }
  },

  async deleteHeldOrder(heldId) {
    try {
      const res = await fetch(`api/hold_order.php?action=delete&id=${heldId}`);
      const data = await res.json();
      if (data.success) {
        Toast.info('Held order removed');
        this.openHeldOrdersModal();
      }
    } catch (e) {
      Toast.error('Failed to delete held order');
    }
  },

  closeAllModals() {
    document.querySelectorAll('.modal-overlay').forEach(modal => {
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    });
    document.body.classList.remove('overflow-hidden');
  }
};
