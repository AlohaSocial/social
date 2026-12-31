/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import GalleryCarousel from '../../../src/components/GalleryCarousel.vue'
import GalleryMedia from '../../../src/components/GalleryMedia.vue'

function photo(index) {
	return {
		id: `a${index}`,
		type: 'image',
		url: `https://cloud.example.org/media/${index}.jpg`,
		preview_url: `https://cloud.example.org/media/${index}-small.jpg`,
		description: `Picture ${index}`,
		blurhash: 'LEHV6nWB2yk8pyo0adR*.7kCMdnj',
		meta: { original: { width: 1600, height: 1200 }, small: { width: 4, height: 3 } },
	}
}

const photos = (count) => Array.from({ length: count }, (_, index) => photo(index + 1))

const mountCarousel = (attachments) => mount(GalleryCarousel, { props: { attachments } })

const slides = (wrapper) => wrapper.findAll('.gallery__slide')
const current = (wrapper) => slides(wrapper).findIndex((slide) => slide.attributes('inert') === undefined)

describe('GalleryCarousel', () => {
	let getContext

	beforeEach(() => {
		getContext = vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
			createImageData: (width, height) => ({ data: new Uint8ClampedArray(width * height * 4) }),
			putImageData: () => {},
		})
	})

	afterEach(() => {
		getContext.mockRestore()
	})

	it('keeps every picture of the set mounted, one of them on stage', () => {
		const wrapper = mountCarousel(photos(8))

		expect(wrapper.findAllComponents(GalleryMedia)).toHaveLength(8)
		expect(slides(wrapper).filter((slide) => slide.attributes('aria-hidden') === 'false')).toHaveLength(1)
		expect(current(wrapper)).toBe(0)
	})

	it('takes the pictures off the stage out of reach of the keyboard', () => {
		const wrapper = mountCarousel(photos(3))
		const offStage = slides(wrapper).slice(1)

		expect(offStage.every((slide) => slide.attributes('inert') !== undefined)).toBe(true)
		expect(offStage.every((slide) => slide.attributes('aria-hidden') === 'true')).toBe(true)
	})

	it('gives every slide one shape, so the timeline does not move while paging', () => {
		const mixed = [
			{ ...photo(1), meta: { original: { width: 1000, height: 1000 } } },
			{ ...photo(2), meta: { original: { width: 3000, height: 1000 } } },
		]
		const wrapper = mountCarousel(mixed)

		expect(wrapper.find('.gallery__stage').attributes('style')).toContain('aspect-ratio: 1')
		expect(wrapper.findAllComponents(GalleryMedia).map((media) => media.props('ratio'))).toEqual([1, 1])
		// a picture of another shape is fitted into the stage, never cropped to it
		expect(wrapper.findAllComponents(GalleryMedia).every((media) => media.props('fit') === 'contain')).toBe(true)
	})

	describe('paging with a pointer', () => {
		it('steps forwards and backwards through the set', async () => {
			const wrapper = mountCarousel(photos(4))

			await wrapper.find('.gallery__step--next').trigger('click')
			expect(current(wrapper)).toBe(1)

			await wrapper.find('.gallery__step--previous').trigger('click')
			expect(current(wrapper)).toBe(0)
		})

		it('wraps around rather than disabling the control the reader is on', async () => {
			const wrapper = mountCarousel(photos(3))

			await wrapper.find('.gallery__step--previous').trigger('click')
			expect(current(wrapper)).toBe(2)
			expect(wrapper.find('.gallery__step--previous').attributes('disabled')).toBeUndefined()

			await wrapper.find('.gallery__step--next').trigger('click')
			expect(current(wrapper)).toBe(0)
		})

		it('jumps straight to a picture from its dot', async () => {
			const wrapper = mountCarousel(photos(5))
			const dots = wrapper.findAll('.gallery__dot')

			expect(dots).toHaveLength(5)
			expect(dots[3].attributes('aria-label')).toBe('Show image 4')

			await dots[3].trigger('click')

			expect(current(wrapper)).toBe(3)
			expect(wrapper.findAll('.gallery__dot')[3].attributes('aria-current')).toBe('true')
			// the dot that is current is a longer bar as well as another colour
			expect(wrapper.findAll('.gallery__dot')[3].classes()).toContain('gallery__dot--current')
			expect(wrapper.findAll('.gallery__dot')[0].attributes('aria-current')).toBeUndefined()
		})

		it('opens the viewer on the picture that is on stage', async () => {
			const wrapper = mountCarousel(photos(3))
			await wrapper.find('.gallery__step--next').trigger('click')

			await wrapper.findAll('button.photo__open')[1].trigger('click')

			expect(wrapper.emitted('open')).toEqual([[1]])
		})
	})

	describe('paging with the keyboard', () => {
		it('pages with the arrow keys without leaving the gallery', async () => {
			const wrapper = mountCarousel(photos(4))
			const gallery = wrapper.find('.gallery')

			expect(gallery.attributes('tabindex')).toBe('0')

			await gallery.trigger('keydown', { key: 'ArrowRight' })
			expect(current(wrapper)).toBe(1)

			await gallery.trigger('keydown', { key: 'ArrowRight' })
			expect(current(wrapper)).toBe(2)

			await gallery.trigger('keydown', { key: 'ArrowLeft' })
			expect(current(wrapper)).toBe(1)
		})

		/**
		 * In a right-to-left page the next picture is the one to the left:
		 * the track, the chevrons and the arrow keys all run that way.
		 */
		describe('in a right-to-left page', () => {
			beforeEach(() => {
				document.documentElement.dir = 'rtl'
			})

			afterEach(() => {
				document.documentElement.dir = ''
			})

			it('pages on with the left arrow and back with the right one', async () => {
				const wrapper = mountCarousel(photos(4))
				const gallery = wrapper.find('.gallery')

				await gallery.trigger('keydown', { key: 'ArrowLeft' })
				await gallery.trigger('keydown', { key: 'ArrowLeft' })
				expect(current(wrapper)).toBe(2)

				await gallery.trigger('keydown', { key: 'ArrowRight' })
				expect(current(wrapper)).toBe(1)
			})

			it('moves the track towards the right, which is where the next slide comes from', async () => {
				const wrapper = mountCarousel(photos(3))

				await wrapper.find('.gallery__step--next').trigger('click')
				await wrapper.find('.gallery__step--next').trigger('click')

				expect(wrapper.find('.gallery__track').attributes('style')).toContain('translateX(200%)')
			})

			it('points each chevron the way it pages', () => {
				const wrapper = mountCarousel(photos(3))

				expect(wrapper.find('.gallery__step--previous').findComponent({ name: 'ChevronRightIcon' }).exists()).toBe(true)
				expect(wrapper.find('.gallery__step--next').findComponent({ name: 'ChevronLeftIcon' }).exists()).toBe(true)
			})
		})

		it('moves the track towards the left in a left-to-right page', async () => {
			const wrapper = mountCarousel(photos(3))

			await wrapper.find('.gallery__step--next').trigger('click')

			expect(wrapper.find('.gallery__track').attributes('style')).toContain('translateX(-100%)')
			expect(wrapper.find('.gallery__step--next').findComponent({ name: 'ChevronRightIcon' }).exists()).toBe(true)
		})

		it('goes to the first and the last picture with Home and End', async () => {
			const wrapper = mountCarousel(photos(6))
			const gallery = wrapper.find('.gallery')

			await gallery.trigger('keydown', { key: 'End' })
			expect(current(wrapper)).toBe(5)

			await gallery.trigger('keydown', { key: 'Home' })
			expect(current(wrapper)).toBe(0)
		})

		it('wraps at both ends, so the keys never stop working', async () => {
			const wrapper = mountCarousel(photos(3))
			const gallery = wrapper.find('.gallery')

			await gallery.trigger('keydown', { key: 'ArrowLeft' })
			expect(current(wrapper)).toBe(2)

			await gallery.trigger('keydown', { key: 'ArrowRight' })
			expect(current(wrapper)).toBe(0)
		})

		it('leaves keys it does not page with to the page', async () => {
			const wrapper = mountCarousel(photos(3))

			await wrapper.find('.gallery').trigger('keydown', { key: 'j' })

			expect(current(wrapper)).toBe(0)
		})
	})

	describe('saying where the reader is', () => {
		it('spells out the position instead of leaving it to the colour of a dot', async () => {
			const wrapper = mountCarousel(photos(8))
			const counter = wrapper.find('.gallery__counter')

			expect(counter.attributes('aria-live')).toBe('polite')
			expect(counter.text()).toBe('1 of 8')

			await wrapper.find('.gallery__step--next').trigger('click')

			expect(wrapper.find('.gallery__counter').text()).toBe('2 of 8')
		})

		it('names the whole gallery and the controls that move it', () => {
			const wrapper = mountCarousel(photos(4))

			expect(wrapper.find('.gallery').attributes('aria-label')).toBe('Gallery of 4 images')
			expect(wrapper.find('.gallery__step--previous').attributes('aria-label')).toBe('Previous image')
			expect(wrapper.find('.gallery__step--next').attributes('aria-label')).toBe('Next image')
		})

		it('starts over when the post is given another set of pictures', async () => {
			const wrapper = mountCarousel(photos(4))
			await wrapper.find('.gallery__step--next').trigger('click')

			await wrapper.setProps({ attachments: photos(3) })

			expect(current(wrapper)).toBe(0)
		})
	})

	describe('in the photo feed', () => {
		it('takes the shape, the crop and the openness it is given', () => {
			const wrapper = mount(GalleryCarousel, { props: { attachments: photos(3), ratio: 0.8, fit: 'cover', openable: false } })

			expect(wrapper.find('.gallery__stage').attributes('style')).toContain('aspect-ratio: 0.8')
			expect(wrapper.findAllComponents(GalleryMedia).every((media) => media.props('fit') === 'cover' && media.props('ratio') === 0.8)).toBe(true)
			expect(wrapper.find('button.photo__open').exists()).toBe(false)
		})
	})

	describe('swiping', () => {
		// jsdom has no PointerEvent: a mouse event carries the coordinates,
		// and the kind of pointer is put on it the way a browser would
		const pointer = (type, pointerType, [clientX, clientY]) => {
			const event = new MouseEvent(type, { bubbles: true, clientX, clientY })
			Object.defineProperty(event, 'pointerType', { value: pointerType })

			return event
		}

		const swipe = async (wrapper, { from = [200, 100], to, pointerType = 'touch' }) => {
			const stage = wrapper.find('.gallery__stage').element
			stage.dispatchEvent(pointer('pointerdown', pointerType, from))
			stage.dispatchEvent(pointer('pointerup', pointerType, to))
			await wrapper.vm.$nextTick()
		}

		it('pages onward when a finger strokes towards the start of the line', async () => {
			const wrapper = mountCarousel(photos(3))

			await swipe(wrapper, { to: [100, 105] })
			expect(current(wrapper)).toBe(1)

			await swipe(wrapper, { to: [300, 95] })
			expect(current(wrapper)).toBe(0)
		})

		it('pages the other way round in a right-to-left page', async () => {
			document.documentElement.dir = 'rtl'
			try {
				const wrapper = mountCarousel(photos(3))

				await swipe(wrapper, { to: [300, 100] })
				expect(current(wrapper)).toBe(1)
			} finally {
				document.documentElement.dir = ''
			}
		})

		it('leaves a stroke that is mostly down to the page, which is scrolling', async () => {
			const wrapper = mountCarousel(photos(3))

			await swipe(wrapper, { to: [150, 300] })

			expect(current(wrapper)).toBe(0)
		})

		it('ignores a nudge too short to mean anything', async () => {
			const wrapper = mountCarousel(photos(3))

			await swipe(wrapper, { to: [180, 100] })

			expect(current(wrapper)).toBe(0)
		})

		it('leaves a mouse drag alone: a pointer has the arrows', async () => {
			const wrapper = mountCarousel(photos(3))

			await swipe(wrapper, { to: [100, 100], pointerType: 'mouse' })

			expect(current(wrapper)).toBe(0)
		})
	})
})
