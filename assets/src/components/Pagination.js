/**
 * Page links for a list, in the shape WordPress's own list tables use.
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Shows the number of rows and the links to the other pages.
 *
 * @param {Object}                 props        Component props.
 * @param {number}                 props.total  How many rows there are in all.
 * @param {number}                 props.page   The page shown, from 1.
 * @param {number}                 props.pages  How many pages there are.
 * @param {(page: number) => void} props.onPage Called with the page to show.
 * @return {Element} The links.
 */
export function Pagination( { total, page, pages, onPage } ) {
	/**
	 * Builds one link, or its greyed-out stand-in when it leads nowhere.
	 *
	 * @param {string}  className The link's own class, such as "next-page".
	 * @param {string}  label     What the link does, for screen readers.
	 * @param {string}  symbol    The arrow shown.
	 * @param {number}  target    The page it leads to.
	 * @param {boolean} enabled   Whether there is such a page.
	 * @return {Element} The link.
	 */
	const link = ( className, label, symbol, target, enabled ) =>
		enabled ? (
			<button
				type="button"
				className={ `${ className } button` }
				onClick={ () => onPage( target ) }
			>
				<span className="screen-reader-text">{ label }</span>
				<span aria-hidden="true">{ symbol }</span>
			</button>
		) : (
			<span
				className="tablenav-pages-navspan button disabled"
				aria-hidden="true"
			>
				{ symbol }
			</span>
		);

	return (
		<div className={ `tablenav-pages${ pages <= 1 ? ' one-page' : '' }` }>
			<span className="displaying-num">
				{ sprintf(
					/* translators: %s: number of rows. */
					_n( '%s item', '%s items', total, 'social-dispatch' ),
					total.toLocaleString()
				) }
			</span>
			<span className="pagination-links">
				{ link(
					'first-page',
					__( 'First page', 'social-dispatch' ),
					'«',
					1,
					page > 1
				) }{ ' ' }
				{ link(
					'prev-page',
					__( 'Previous page', 'social-dispatch' ),
					'‹',
					page - 1,
					page > 1
				) }{ ' ' }
				<span className="paging-input">
					<span className="tablenav-paging-text">
						{ sprintf(
							/* translators: 1: current page, 2: number of pages. */
							__( '%1$d of %2$d', 'social-dispatch' ),
							page,
							Math.max( 1, pages )
						) }
					</span>
				</span>{ ' ' }
				{ link(
					'next-page',
					__( 'Next page', 'social-dispatch' ),
					'›',
					page + 1,
					page < pages
				) }{ ' ' }
				{ link(
					'last-page',
					__( 'Last page', 'social-dispatch' ),
					'»',
					pages,
					page < pages
				) }
			</span>
		</div>
	);
}
