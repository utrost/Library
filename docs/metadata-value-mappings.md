# Publisher and subject value mappings

Library retains the source publisher and each source subject on its book. **Publisher and subject names** in the Library navigation groups alternative spellings for browsing. A mapping is private to one Nextcloud account and never writes EPUB, OPF, PDF, CBZ or Nextcloud Files metadata.

Open **Discover → Publishers** to browse preferred names and their publication counts. Search or sort the list, then select a publisher to open its catalogue filter. Browser Back restores your place in the directory. Shared shelves count only readable publications. When a shared count is partial, **Continue counting** checks the next set of books. Catalogue managers can open **Group spellings and translations** or **Merge publishers** directly from the directory.

1. Search existing values with at least three characters.
2. Enter an exact source value and the preferred label. The preferred label may be an existing value or a new name.
3. Preview the count and a sample of affected books, then save.
4. Remove the mapping to restore separate results. A mapping can be changed by saving the same source again with another preferred label.

The catalogue's publisher and subject suggestions collapse mapped source names into their preferred label. Selecting either a preferred label or a mapped source value returns the books grouped under that label. General search also recognizes a preferred label, while the book details continue showing the original source value. Chained mappings are refused to keep removal predictable. A single preferred label can group several source spellings.

Mappings only affect browsing. To consolidate recorded subject assignments and update catalogue exports, use **Select subjects to merge** in [Subjects](user-guide.md#browse-and-edit-subjects). A merge leaves existing mappings in place. A saved filter continues to follow those mappings and any broader-topic relationships. Without either, the old label matches only publications that still carry it, including assignments restored by Undo.

## Merge publishers

Open **Review and cleanup → Publisher and subject names → Publishers → Merge publishers**. Under **Publishers to merge**, search for and select one to seven recorded credits. Select the destination under **Publisher to keep**. Use **Review change** to review the affected publications and their before and after values. Choose **Apply reviewed changes** to consolidate publishers throughout your catalogue. A job can affect up to 5,000 publications. **Recent changes** opens the jobs list so you can return to progress, conflicts and Undo.

The merge updates book details, filters, suggestions, and corrected metadata exports. Use **Save this search** in the catalogue to keep publisher filters. Existing spelling mappings and saved-search definitions keep their values. If an old saved filter has a spelling mapping, it continues to follow that mapping. Otherwise it only matches books still credited with the old name and may return zero results. Choose a publisher to keep that has no mapping to another name. Use **Undo** from the job receipt to restore assignments on unchanged books. Later changes are shown as conflicts. The merge and undo preserve source files, including on managed shelves.

Alpha.16 also stores explicit empty scanner candidates for publication fields, so a manually supplied publisher or subject can be reset to no source value after a new scan. For newly extracted subject/classification lists, `field_values.subjectsOriginal` and `field_values.classificationsOriginal` retain the bounded pre-normalization source representation when it differs. Existing records gain these values on a later metadata scan. The detail page compares normalized lists, so it does not show a false conflict merely because a JSON array is displayed as chips.

The search document now includes publisher. `library_items.search_index_version` marks the derived index revision; the bounded background job and `occ library:search:rebuild` update existing books without re-extracting their files. The optimized command appends publisher grams to intact older search rows and fully rebuilds rows whose scanner fingerprint is missing. Search rebuild leaves canonical metadata and duplicate detection untouched. Human acceptance and exact NC33–35 package verification remain open.
